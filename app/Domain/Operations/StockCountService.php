<?php

namespace App\Domain\Operations;

use App\Support\Audit;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Physical stock counts ("stock ginti"). Staff enter counted quantities while the shop keeps
 * selling; each line remembers the warehouse stock at the moment it was first counted, and on
 * completion the difference (counted - expected) is applied to the CURRENT balance through the
 * stock ledger, so sales made during the count are never double-counted. Closed counts are
 * immutable (app guard + database triggers).
 */
final class StockCountService
{
    public const PERMISSIONS = [
        'inventory.count' => ['Count stock', 'Enter counted quantities on stock counts. Starting, completing and cancelling a count needs Adjust inventory.'],
    ];

    public const READERS = ['inventory.count', 'inventory.adjust'];

    public function __construct(private StockLedger $ledger) {}

    public static function quantity(mixed $value): ?string
    {
        return $value === null ? null : bcadd((string) $value, '0', 3);
    }

    public static function cost(mixed $value): ?string
    {
        return $value === null ? null : bcadd((string) $value, '0', 4);
    }

    private static function iso(mixed $value): ?string
    {
        return $value ? Carbon::parse($value, 'UTC')->toIso8601String() : null;
    }

    /** Current average unit cost of a balance, else the product's cost price (4 dp). */
    public static function averageCost(mixed $quantity, mixed $costValue, mixed $costPrice): string
    {
        if ($quantity !== null && bccomp((string) $quantity, '0', 3) > 0) {
            return Decimal::round(bcdiv((string) $costValue, (string) $quantity, 12), 4);
        }

        return bcadd((string) ($costPrice ?? '0'), '0', 4);
    }

    public function find(TenantContext $c, string $uuid, bool $lock = false): object
    {
        $q = DB::table('stock_counts')->where('tenant_id', $c->tenant->id)->where('public_id', $uuid);
        $count = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_unless($count, 404, 'Stock count not found.');

        return $count;
    }

    public function canRead(TenantContext $c, int $branchId): bool
    {
        return $c->allows('inventory.count', $branchId) || $c->allows('inventory.adjust', $branchId);
    }

    /** What the current user may do and see on this count. */
    public function abilities(TenantContext $c, object $count): array
    {
        $manage = $c->allows('inventory.adjust', $count->branch_id);
        $open = $count->status === 'in_progress';

        return [
            'count' => $open && ($manage || $c->allows('inventory.count', $count->branch_id)),
            'manage' => $open && $manage,
            'view_cost' => $c->allows('products.view_cost', $count->branch_id),
            // Blind counts hide system quantities from counters until the count is completed.
            'see_expected' => ! $count->blind || $manage || $count->status === 'completed',
        ];
    }

    /** The category and all of its descendants. */
    public function categoryIds(int $tenantId, int $categoryId): array
    {
        $all = DB::table('product_categories')->where('tenant_id', $tenantId)->get(['id', 'parent_id'])->groupBy('parent_id');
        $ids = [$categoryId];
        $queue = [$categoryId];
        while ($queue) {
            $id = array_shift($queue);
            foreach ($all->get($id, collect()) as $child) {
                if (! in_array((int) $child->id, $ids, true)) {
                    $ids[] = (int) $child->id;
                    $queue[] = (int) $child->id;
                }
            }
        }

        return $ids;
    }

    private function countable(int $tenantId): Builder
    {
        return DB::table('products')->where('tenant_id', $tenantId)->where('track_stock', true)->whereNull('deleted_at');
    }

    /** @return array{0: object, 1: bool} the count and whether this was a replay */
    public function start(TenantContext $c, object $branch, object $warehouse, array $d): array
    {
        $payload = $d;
        unset($payload['idempotency_key']);
        $hash = SupplierLedger::hash(['kind' => 'stock_count', 'payload' => $payload]);
        $key = $d['idempotency_key'];
        $replay = function () use ($c, $key, $hash) {
            $old = DB::table('stock_counts')->where('tenant_id', $c->tenant->id)->where('idempotency_key', $key)->first();
            if ($old) {
                abort_unless(hash_equals($old->payload_hash, $hash) && (int) $old->created_by === $c->user->id, 409, 'Idempotency key is bound to a different stock count.');
            }

            return $old;
        };
        $category = null;
        if ($d['scope'] === 'category') {
            $category = DB::table('product_categories')->where('tenant_id', $c->tenant->id)->where('public_id', $d['category'])->first();
            abort_unless($category, 404, 'Category not found.');
        }

        try {
            return DB::transaction(function () use ($c, $branch, $warehouse, $d, $hash, $key, $replay, $category) {
                // The branch lock serializes count starts, so two managers cannot open two counts at once.
                DB::table('branches')->where('id', $branch->id)->lockForUpdate()->first();
                if ($old = $replay()) {
                    return [$old, true];
                }
                $open = DB::table('stock_counts')->where('tenant_id', $c->tenant->id)->where('warehouse_id', $warehouse->id)->where('status', 'in_progress')->first();
                if ($open) {
                    Decimal::fail('warehouse', 'Stock count '.$open->number.' is already in progress for this warehouse. Complete or cancel it first.');
                }
                $products = $this->countable($c->tenant->id);
                if ($d['scope'] === 'category') {
                    $products->whereIn('category_id', $this->categoryIds($c->tenant->id, $category->id));
                } elseif ($d['scope'] === 'products') {
                    $found = DB::table('products')->where('tenant_id', $c->tenant->id)->whereIn('public_id', $d['products'])->get(['public_id', 'name', 'track_stock', 'deleted_at'])->keyBy('public_id');
                    $missing = array_values(array_filter($d['products'], fn ($uuid) => ! $found->has($uuid) || $found[$uuid]->deleted_at !== null));
                    if ($missing) {
                        Decimal::fail('products', count($missing) === 1 ? 'A selected product was not found.' : count($missing).' selected products were not found.');
                    }
                    $services = $found->filter(fn ($p) => ! $p->track_stock)->pluck('name')->all();
                    if ($services) {
                        Decimal::fail('products', 'Only stock-tracked products can be counted: '.implode(', ', array_slice($services, 0, 10)).(count($services) > 10 ? ' and '.(count($services) - 10).' more' : '').'.');
                    }
                    $products->whereIn('public_id', $d['products']);
                }
                if (! (clone $products)->exists()) {
                    Decimal::fail('scope', 'No stock-tracked products in this scope.');
                }
                $uuid = (string) Str::uuid();
                // Date part follows the business day (tenant timezone), like purchase orders.
                $number = 'TP-CNT-'.now($c->tenant->timezone ?: 'UTC')->format('ymd').'-'.strtoupper(str_replace('-', '', $uuid));
                $id = DB::table('stock_counts')->insertGetId([
                    'tenant_id' => $c->tenant->id, 'public_id' => $uuid, 'number' => $number, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
                    'scope' => $d['scope'], 'category_id' => $category?->id, 'blind' => (bool) ($d['blind'] ?? false), 'note' => $d['note'] ?? null, 'status' => 'in_progress',
                    'created_by' => $c->user->id, 'idempotency_key' => $key, 'payload_hash' => $hash, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $now = now()->format('Y-m-d H:i:s');
                DB::table('stock_count_lines')->insertUsing(
                    ['tenant_id', 'stock_count_id', 'product_id', 'created_at', 'updated_at'],
                    $products->orderBy('id')->selectRaw('?, ?, id, ?, ?', [$c->tenant->id, $id, $now, $now])
                );
                $lines = DB::table('stock_count_lines')->where('stock_count_id', $id)->count();
                Audit::record('stock_count.started', $c->tenant->id, $uuid, ['warehouse' => $warehouse->public_id, 'scope' => $d['scope'], 'lines' => $lines, 'blind' => (bool) ($d['blind'] ?? false)]);

                return [DB::table('stock_counts')->find($id), false];
            }, 3);
        } catch (QueryException $e) {
            $old = $replay();
            if (! $old) {
                throw $e;
            }

            return [$old, true];
        }
    }

    /** Lines of a count with everything a Line needs; filter by product ids or page it. */
    public function lineQuery(TenantContext $c, object $count): Builder
    {
        return DB::table('stock_count_lines as l')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->leftJoin('product_categories as pc', 'pc.id', '=', 'p.category_id')
            ->leftJoin('stock_balances as b', function ($j) use ($c, $count) {
                $j->on('b.product_id', '=', 'l.product_id')->where('b.tenant_id', $c->tenant->id)->where('b.warehouse_id', $count->warehouse_id);
            })
            ->leftJoin('users as u', 'u.id', '=', 'l.counted_by')
            ->where('l.tenant_id', $c->tenant->id)->where('l.stock_count_id', $count->id)
            ->select([
                'l.id', 'l.product_id', 'l.expected_quantity', 'l.counted_quantity', 'l.counted_at', 'l.variance_quantity', 'l.unit_cost', 'l.variance_value', 'l.note', 'l.applied_at',
                'p.public_id as product_public_id', 'p.name as product_name', 'p.sku as product_sku', 'p.type as product_type', 'p.unit as product_unit', 'p.cost_price', 'p.serial_tracking as product_serial_tracking',
                'pc.name as category_name', 'b.quantity as balance_quantity', 'b.cost_value as balance_cost', 'u.name as counted_by_name',
            ])
            ->selectSub(DB::table('product_barcodes as pb')->whereColumn('pb.product_id', 'p.id')->whereColumn('pb.tenant_id', 'p.tenant_id')->orderBy('pb.id')->limit(1)->select('pb.barcode'), 'barcode');
    }

    /** One Line as returned by every endpoint, with blind and cost rules applied. */
    public function line(object $row, object $count, array $can): array
    {
        $see = $can['see_expected'];
        $open = $count->status === 'in_progress';
        $counted = self::quantity($row->counted_quantity);
        $variance = null;
        $unit = null;
        $value = null;
        if ($counted !== null) {
            if ($row->applied_at !== null) {
                $variance = self::quantity($row->variance_quantity);
                $unit = self::cost($row->unit_cost);
                $value = self::cost($row->variance_value);
            } elseif ($row->expected_quantity !== null) {
                $variance = bcsub($counted, self::quantity($row->expected_quantity), 3);
                if ($open) {
                    $unit = self::averageCost($row->balance_quantity, $row->balance_cost, $row->cost_price);
                    $value = Decimal::multiply($variance, $unit, 4);
                }
            }
        }

        return [
            'product' => [
                'public_id' => $row->product_public_id, 'name' => $row->product_name, 'sku' => $row->product_sku, 'type' => $row->product_type, 'unit' => $row->product_unit,
                'barcode' => $row->barcode, 'category' => $row->category_name, 'serial_tracking' => $row->product_serial_tracking ?? 'none',
            ],
            'expected_quantity' => $see ? self::quantity($row->expected_quantity) : null,
            'current_quantity' => $see && $open ? self::quantity($row->balance_quantity ?? '0') : null,
            'counted_quantity' => $counted, 'counted_by' => $row->counted_by_name, 'counted_at' => self::iso($row->counted_at),
            'variance_quantity' => $see ? $variance : null,
            'unit_cost' => $can['view_cost'] ? $unit : null,
            'variance_value' => $see && $can['view_cost'] ? $value : null,
            'note' => $row->note,
        ];
    }

    public function progress(array $countIds): array
    {
        return DB::table('stock_count_lines')->whereIn('stock_count_id', $countIds)->groupBy('stock_count_id')
            ->selectRaw('stock_count_id, COUNT(*) as total, COUNT(counted_quantity) as counted')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->stock_count_id => ['total' => (int) $r->total, 'counted' => (int) $r->counted]])->all();
    }

    /** Totals from counted lines: frozen at completion, live (current cost) while in progress. */
    private function totals(object $count, iterable $rows, int $total, bool $withValues): array
    {
        $counted = 0;
        $withVariance = 0;
        $surplusQ = $shortageQ = '0.000';
        $surplusV = $shortageV = '0.0000';
        foreach ($rows as $row) {
            $counted++;
            $variance = $row['variance'];
            $sign = bccomp($variance, '0', 3);
            if ($sign === 0) {
                continue;
            }
            $withVariance++;
            if ($sign > 0) {
                $surplusQ = bcadd($surplusQ, $variance, 3);
                $surplusV = bcadd($surplusV, $row['value'] ?? '0', 4);
            } else {
                $shortageQ = bcadd($shortageQ, $variance, 3);
                $shortageV = bcadd($shortageV, $row['value'] ?? '0', 4);
            }
        }

        return [
            'total' => $total, 'counted' => $counted, 'uncounted' => $total - $counted, 'with_variance' => $withVariance,
            'surplus_quantity' => $surplusQ, 'shortage_quantity' => $shortageQ,
            'surplus_value' => $withValues ? $surplusV : null, 'shortage_value' => $withValues ? $shortageV : null, 'net_value' => $withValues ? bcadd($surplusV, $shortageV, 4) : null,
        ];
    }

    public function summary(TenantContext $c, object $count, array $can): array
    {
        if ($count->status === 'completed' && $count->summary) {
            $summary = json_decode($count->summary, true);
        } else {
            $total = DB::table('stock_count_lines')->where('stock_count_id', $count->id)->count();
            if (! $can['see_expected']) {
                $counted = DB::table('stock_count_lines')->where('stock_count_id', $count->id)->whereNotNull('counted_quantity')->count();

                return ['total' => $total, 'counted' => $counted, 'uncounted' => $total - $counted];
            }
            $open = $count->status === 'in_progress';
            $rows = DB::table('stock_count_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')
                ->leftJoin('stock_balances as b', function ($j) use ($c, $count) {
                    $j->on('b.product_id', '=', 'l.product_id')->where('b.tenant_id', $c->tenant->id)->where('b.warehouse_id', $count->warehouse_id);
                })
                ->where('l.stock_count_id', $count->id)->whereNotNull('l.counted_quantity')
                ->select(['l.counted_quantity', 'l.expected_quantity', 'b.quantity', 'b.cost_value', 'p.cost_price'])->cursor()
                ->map(function ($r) use ($open) {
                    $variance = bcsub(self::quantity($r->counted_quantity), self::quantity($r->expected_quantity ?? $r->counted_quantity), 3);

                    return ['variance' => $variance, 'value' => $open ? Decimal::multiply($variance, self::averageCost($r->quantity, $r->cost_value, $r->cost_price), 4) : null];
                });
            // A cancelled count never touched stock, so it has no money value.
            $summary = $this->totals($count, $rows, $total, $open);
        }
        if (! $can['see_expected']) {
            return ['total' => $summary['total'], 'counted' => $summary['counted'], 'uncounted' => $summary['uncounted']];
        }
        if (! $can['view_cost']) {
            $summary['surplus_value'] = $summary['shortage_value'] = $summary['net_value'] = null;
        }

        return $summary;
    }

    public function listItem(object $count, array $refs, array $progress): array
    {
        $category = $count->category_id ? ($refs['categories'][$count->category_id] ?? null) : null;
        $warehouse = $refs['warehouses'][$count->warehouse_id] ?? null;

        return [
            'public_id' => $count->public_id, 'number' => $count->number, 'status' => $count->status, 'scope' => $count->scope,
            'category' => $category ? ['public_id' => $category->public_id, 'name' => $category->name] : null,
            'blind' => (bool) $count->blind,
            'warehouse' => $warehouse ? ['public_id' => $warehouse->public_id, 'name' => $warehouse->name] : null,
            'note' => $count->note, 'created_by' => $refs['users'][$count->created_by]->name ?? null,
            'created_at' => self::iso($count->created_at), 'completed_at' => self::iso($count->completed_at), 'cancelled_at' => self::iso($count->cancelled_at),
            'progress' => $progress[$count->id] ?? ['total' => 0, 'counted' => 0],
        ];
    }

    /** Lookup tables for list items. */
    public function refs(TenantContext $c, iterable $counts): array
    {
        $counts = collect($counts);

        return [
            'categories' => DB::table('product_categories')->where('tenant_id', $c->tenant->id)->whereIn('id', $counts->pluck('category_id')->filter()->unique())->get(['id', 'public_id', 'name'])->keyBy('id')->all(),
            'warehouses' => DB::table('warehouses')->where('tenant_id', $c->tenant->id)->whereIn('id', $counts->pluck('warehouse_id')->unique())->get(['id', 'public_id', 'name'])->keyBy('id')->all(),
            'users' => DB::table('users')->whereIn('id', $counts->pluck('created_by')->merge($counts->pluck('completed_by'))->merge($counts->pluck('cancelled_by'))->filter()->unique())->get(['id', 'name'])->keyBy('id')->all(),
        ];
    }

    public function detail(TenantContext $c, object $count): array
    {
        $refs = $this->refs($c, [$count]);
        $can = $this->abilities($c, $count);
        $branch = DB::table('branches')->where('id', $count->branch_id)->first(['public_id', 'name']);

        return $this->listItem($count, $refs, $this->progress([$count->id])) + [
            'branch' => ['public_id' => $branch->public_id, 'name' => $branch->name],
            'completion_note' => $count->completion_note, 'cancel_reason' => $count->cancel_reason,
            'completed_by' => $count->completed_by ? ($refs['users'][$count->completed_by]->name ?? null) : null,
            'cancelled_by' => $count->cancelled_by ? ($refs['users'][$count->cancelled_by]->name ?? null) : null,
            'can' => $can,
            'summary' => $this->summary($c, $count, $can),
        ];
    }

    /** Set semantics: each entry sets (or clears) one product's counted quantity. */
    public function saveLines(TenantContext $c, string $uuid, array $entries): array
    {
        return DB::transaction(function () use ($c, $uuid, $entries) {
            $count = $this->find($c, $uuid, true);
            if ($count->status !== 'in_progress') {
                Decimal::fail('status', 'This stock count is '.str_replace('_', ' ', $count->status).' and can no longer be changed.');
            }
            $products = DB::table('products')->where('tenant_id', $c->tenant->id)->whereIn('public_id', array_column($entries, 'product'))->get()->keyBy('public_id');
            $existing = DB::table('stock_count_lines')->where('stock_count_id', $count->id)->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id');
            $now = now();
            $saved = [];
            foreach ($entries as $i => $entry) {
                $p = $products->get($entry['product']);
                if (! $p || ($p->deleted_at !== null && ! $existing->has($p->id))) {
                    Decimal::fail("lines.$i.product", 'This product was not found.');
                }
                $value = $entry['counted_quantity'] ?? null;
                if ($value !== null || ! $existing->has($p->id)) {
                    if ($p->deleted_at !== null) {
                        Decimal::fail("lines.$i.product", $p->name.' has been deleted and cannot be counted.');
                    }
                    if (! $p->track_stock) {
                        Decimal::fail("lines.$i.product", $p->name.' is not a stock-tracked product and cannot be counted.');
                    }
                }
                if ($value !== null) {
                    $value = bcadd($value, '0', 3);
                    if ($p->type === 'standard' && bccomp($value, bcdiv($value, '1', 0), 3) !== 0) {
                        Decimal::fail("lines.$i.counted_quantity", $p->name.' is counted in whole units.');
                    }
                }
                $line = $existing->get($p->id);
                if (! $line) {
                    $id = DB::table('stock_count_lines')->insertGetId(['tenant_id' => $c->tenant->id, 'stock_count_id' => $count->id, 'product_id' => $p->id, 'created_at' => $now, 'updated_at' => $now]);
                    $line = DB::table('stock_count_lines')->find($id);
                }
                $changes = ['updated_at' => $now];
                if ($value === null) {
                    // Recount: the next count takes a fresh snapshot.
                    $changes += ['counted_quantity' => null, 'expected_quantity' => null, 'counted_by' => null, 'counted_at' => null];
                } else {
                    if ($line->counted_quantity === null) {
                        $balance = DB::table('stock_balances')->where('tenant_id', $c->tenant->id)->where('warehouse_id', $count->warehouse_id)->where('product_id', $p->id)->value('quantity');
                        $changes['expected_quantity'] = self::quantity($balance ?? '0');
                    }
                    $changes += ['counted_quantity' => $value, 'counted_by' => $c->user->id, 'counted_at' => $now];
                }
                if (array_key_exists('note', $entry)) {
                    $note = $entry['note'] === null ? null : trim((string) $entry['note']);
                    $changes['note'] = $note === '' ? null : $note;
                }
                DB::table('stock_count_lines')->where('id', $line->id)->update($changes);
                $saved[] = $p->id;
            }
            DB::table('stock_counts')->where('id', $count->id)->update(['updated_at' => $now]);
            $can = $this->abilities($c, $count);
            $rows = $this->lineQuery($c, $count)->whereIn('l.product_id', $saved)->get()->keyBy('product_id');

            return [
                'lines' => array_map(fn ($id) => $this->line($rows[$id], $count, $can), $saved),
                'progress' => $this->progress([$count->id])[$count->id] ?? ['total' => 0, 'counted' => 0],
            ];
        }, 3);
    }

    /** @return array{0: object, 1: bool} the completed count and whether this was a replay */
    public function complete(TenantContext $c, object $current, array $d): array
    {
        return DB::transaction(function () use ($c, $current, $d) {
            // Lock order (same as sales, receipts and adjustments): branch, count, products by id, stock balances.
            DB::table('branches')->where('id', $current->branch_id)->lockForUpdate()->first();
            $count = $this->find($c, $current->public_id, true);
            if ($count->status === 'completed') {
                abort_unless($count->completion_key === $d['idempotency_key'], 409, 'This stock count was already completed.');

                return [$count, true];
            }
            if ($count->status !== 'in_progress') {
                Decimal::fail('status', 'A cancelled stock count cannot be completed.');
            }
            $lines = DB::table('stock_count_lines')->where('stock_count_id', $count->id)->whereNotNull('counted_quantity')->orderBy('product_id')->get();
            if ($lines->isEmpty()) {
                Decimal::fail('lines', 'Count at least one item before completing.');
            }
            $products = DB::table('products')->where('tenant_id', $c->tenant->id)->whereIn('id', $lines->pluck('product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $blocked = $lines->map(fn ($l) => $products->get($l->product_id))->filter(fn ($p) => ! $p || $p->deleted_at !== null || ! $p->track_stock);
            if ($blocked->isNotEmpty()) {
                Decimal::fail('lines', 'These products can no longer be counted: '.$blocked->pluck('name')->implode(', ').'. Clear their counted quantity (recount) and try again.');
            }
            // A quantity-only count cannot say which serial numbers are missing or extra, so it
            // never adjusts serial-tracked stock; matching counts are fine.
            $serialVariance = $lines->filter(fn ($l) => SerialNumbers::serialized($products[$l->product_id])
                && bccomp(bcsub(self::quantity($l->counted_quantity), self::quantity($l->expected_quantity ?? '0'), 3), '0', 3) !== 0);
            if ($serialVariance->isNotEmpty()) {
                Decimal::fail('lines', 'Adjust serial items with a stock adjustment that names the serial numbers: '
                    .$serialVariance->map(fn ($l) => $products[$l->product_id]->name)->implode(', ').'.');
            }
            $balances = DB::table('stock_balances')->where('tenant_id', $c->tenant->id)->where('warehouse_id', $count->warehouse_id)->whereIn('product_id', $lines->pluck('product_id'))
                ->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');
            $reason = 'Stock count '.$count->number;
            $now = now();
            $errors = [];
            $applied = [];
            foreach ($lines as $line) {
                $p = $products[$line->product_id];
                $balance = $balances->get($line->product_id);
                $variance = bcsub(self::quantity($line->counted_quantity), self::quantity($line->expected_quantity ?? '0'), 3);
                $unit = self::averageCost($balance?->quantity, $balance?->cost_value, $p->cost_price);
                $value = '0.0000';
                if (bccomp($variance, '0', 3) !== 0) {
                    try {
                        $value = $this->ledger->move($c->tenant->id, $count->branch_id, $count->warehouse_id, $p, $variance, 'count', 'stock_count', $count->public_id, $c->user->id,
                            mb_substr($reason.($line->note ? ': '.$line->note : ''), 0, 255), $unit);
                    } catch (ValidationException $e) {
                        $errors[] = $p->name.': '.collect($e->errors())->flatten()->first();

                        continue;
                    }
                }
                $applied[] = ['id' => $line->id, 'variance' => $variance, 'unit' => $unit, 'value' => bcadd($value, '0', 4)];
            }
            if ($errors) {
                // Nothing is applied unless every line can be applied.
                throw ValidationException::withMessages(['lines' => $errors]);
            }
            // Lines first: the closed-count trigger forbids touching the parent afterwards.
            foreach ($applied as $a) {
                DB::table('stock_count_lines')->where('id', $a['id'])->update(['variance_quantity' => $a['variance'], 'unit_cost' => $a['unit'], 'variance_value' => $a['value'], 'applied_at' => $now, 'updated_at' => $now]);
            }
            $total = DB::table('stock_count_lines')->where('stock_count_id', $count->id)->count();
            $summary = $this->totals($count, array_map(fn ($a) => ['variance' => $a['variance'], 'value' => $a['value']], $applied), $total, true);
            DB::table('stock_counts')->where('id', $count->id)->update([
                'status' => 'completed', 'completed_by' => $c->user->id, 'completed_at' => $now, 'completion_note' => $d['note'] ?? null,
                'completion_key' => $d['idempotency_key'], 'summary' => json_encode($summary), 'updated_at' => $now,
            ]);
            Audit::record('stock_count.completed', $c->tenant->id, $count->public_id, ['counted' => $summary['counted'], 'with_variance' => $summary['with_variance'], 'net_value' => $summary['net_value']]);

            return [DB::table('stock_counts')->find($count->id), false];
        }, 3);
    }

    public function cancel(TenantContext $c, object $current, string $reason): object
    {
        return DB::transaction(function () use ($c, $current, $reason) {
            $count = $this->find($c, $current->public_id, true);
            if ($count->status !== 'in_progress') {
                Decimal::fail('status', $count->status === 'cancelled' ? 'This stock count is already cancelled.' : 'A completed stock count cannot be cancelled.');
            }
            DB::table('stock_counts')->where('id', $count->id)->update(['status' => 'cancelled', 'cancelled_by' => $c->user->id, 'cancelled_at' => now(), 'cancel_reason' => trim($reason), 'updated_at' => now()]);
            Audit::record('stock_count.cancelled', $c->tenant->id, $count->public_id, ['reason' => trim($reason)]);

            return DB::table('stock_counts')->find($count->id);
        }, 3);
    }

    /** Exact barcode, then case-insensitive SKU, among non-deleted products. */
    public function lookup(TenantContext $c, object $count, string $code): array
    {
        $code = trim($code);
        $product = DB::table('product_barcodes as pb')->join('products as p', 'p.id', '=', 'pb.product_id')
            ->where('pb.tenant_id', $c->tenant->id)->where('pb.barcode', $code)->whereNull('p.deleted_at')->select('p.*')->first()
            ?? DB::table('products')->where('tenant_id', $c->tenant->id)->whereNull('deleted_at')->whereRaw('LOWER(sku) = ?', [mb_strtolower($code)])->orderBy('id')->first();
        if (! $product) {
            return ['line' => null, 'product' => null];
        }
        $row = $this->lineQuery($c, $count)->where('l.product_id', $product->id)->first();

        return [
            'line' => $row ? $this->line($row, $count, $this->abilities($c, $count)) : null,
            'product' => ['public_id' => $product->public_id, 'name' => $product->name, 'sku' => $product->sku, 'type' => $product->type, 'track_stock' => (bool) $product->track_stock, 'serial_tracking' => $product->serial_tracking ?? 'none'],
        ];
    }
}
