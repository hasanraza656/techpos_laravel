<?php

namespace App\Http\Controllers\Api;

use App\Domain\Operations\Decimal;
use App\Domain\Operations\OperationScope;
use App\Domain\Operations\SupplierLedger;
use App\Http\Controllers\Controller;
use App\Services\Entitlements;
use App\Support\Audit;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Purchase orders: optional, editable while draft, frozen once placed. Not financial history
 * (that is the goods receipt), so rows are app-enforced rather than trigger-immutable.
 */
class PurchaseOrderController extends Controller
{
    public const QUANTITY = '/^\d{1,7}(?:\.\d{1,3})?$/';

    public const COST = '/^\d{1,10}(?:\.\d{1,4})?$/';

    private const READERS = ['purchases.create', 'purchases.receive'];

    private function rules(bool $create): array
    {
        return [
            'supplier' => 'required|uuid', 'branch' => 'required|uuid', 'warehouse' => 'required|uuid', 'expected_date' => 'nullable|date_format:Y-m-d',
            'reference' => 'nullable|string|max:120', 'note' => 'nullable|string|max:1000',
            'lines' => 'required|array|min:1|max:200', 'lines.*' => 'required|array:product,quantity,unit_cost', 'lines.*.product' => 'required|uuid|distinct',
            'lines.*.quantity' => ['required', 'string', 'regex:'.self::QUANTITY], 'lines.*.unit_cost' => ['required', 'string', 'regex:'.self::COST],
        ] + ($create ? ['idempotency_key' => 'required|uuid'] : ['version' => 'required|integer|min:1']);
    }

    private const MESSAGES = ['lines.*.quantity.regex' => 'Quantity must be a positive number with at most 3 decimal places.', 'lines.*.unit_cost.regex' => 'Unit cost must be a non-negative amount with at most 4 decimal places.', 'lines.*.product.distinct' => 'Each product can appear only once.'];

    private function order(TenantContext $c, string $uuid, bool $lock = false): object
    {
        $q = DB::table('purchase_orders')->where('tenant_id', $c->tenant->id)->where('public_id', $uuid);
        $po = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_unless($po, 404, 'Purchase order not found.');

        return $po;
    }

    private function canRead(TenantContext $c, int $branchId): bool
    {
        return $c->allows('purchases.create', $branchId) || $c->allows('purchases.receive', $branchId);
    }

    /** Validates supplier and lines; returns [supplier, products keyed by public id, normalized lines]. */
    private function resolve(TenantContext $c, array $d): array
    {
        $supplier = DB::table('suppliers')->where('tenant_id', $c->tenant->id)->where('public_id', $d['supplier'])->whereNull('deleted_at')->first();
        abort_unless($supplier, 404, 'Supplier not found.');
        $products = DB::table('products')->where('tenant_id', $c->tenant->id)->whereIn('public_id', array_column($d['lines'], 'product'))->whereNull('deleted_at')->get()->keyBy('public_id');
        $lines = [];
        foreach ($d['lines'] as $i => $l) {
            $p = $products->get($l['product']);
            if (! $p) {
                Decimal::fail("lines.$i.product", 'This product was not found.');
            }
            if (! $p->track_stock) {
                Decimal::fail("lines.$i.product", 'A non-stock service cannot be purchased into stock.');
            }
            $qty = Decimal::input($l['quantity'], 3);
            if (bccomp($qty, '0', 3) <= 0) {
                Decimal::fail("lines.$i.quantity", 'Quantity must be positive.');
            }
            if ($p->type === 'standard' && bccomp($qty, bcdiv($qty, '1', 0), 3) !== 0) {
                Decimal::fail("lines.$i.quantity", 'This product requires whole units.');
            }
            $lines[] = ['product_id' => $p->id, 'quantity_ordered' => $qty, 'unit_cost' => Decimal::input($l['unit_cost'], 4)];
        }

        return [$supplier, $lines];
    }

    private function writeLines(int $tenantId, int $orderId, array $lines): void
    {
        foreach ($lines as $position => $line) {
            DB::table('purchase_order_lines')->insert($line + ['tenant_id' => $tenantId, 'public_id' => (string) Str::uuid(), 'purchase_order_id' => $orderId, 'position' => $position, 'quantity_received' => '0.000']);
        }
    }

    /** Ordered and received value of each order, from its lines. */
    private function totals(TenantContext $c, array $orderIds): array
    {
        $out = [];
        foreach (DB::table('purchase_order_lines')->where('tenant_id', $c->tenant->id)->whereIn('purchase_order_id', $orderIds)->get()->groupBy('purchase_order_id') as $id => $lines) {
            $out[$id] = [
                'lines_count' => $lines->count(),
                'total_ordered' => Decimal::sum($lines->map(fn ($l) => Decimal::multiply((string) $l->quantity_ordered, (string) $l->unit_cost, 2))),
                'total_received_value' => Decimal::sum($lines->map(fn ($l) => Decimal::multiply((string) $l->quantity_received, (string) $l->unit_cost, 2))),
            ];
        }

        return $out;
    }

    public function index(Request $r, TenantContext $c, OperationScope $scope)
    {
        $d = $r->validate(['status' => 'nullable|in:draft,ordered,partially_received,received,cancelled', 'supplier' => 'nullable|uuid', 'branch' => 'nullable|uuid', 'q' => 'nullable|string|max:120', 'page' => 'sometimes|integer|min:1']);
        $allowed = $scope->branchIds(self::READERS);
        abort_if($allowed === [], 403, 'You do not have permission for this action.');
        app(Entitlements::class)->authorize($c->tenant->id, 'purchases');
        $q = DB::table('purchase_orders')->where('tenant_id', $c->tenant->id);
        if ($allowed !== null) {
            $q->whereIn('branch_id', $allowed);
        }
        if (! empty($d['branch'])) {
            $b = DB::table('branches')->where('tenant_id', $c->tenant->id)->where('public_id', $d['branch'])->first();
            abort_unless($b, 404, 'Branch not found.');
            abort_unless($this->canRead($c, $b->id), 403, 'You do not have permission for this action.');
            $q->where('branch_id', $b->id);
        }
        if (! empty($d['supplier'])) {
            $supplier = DB::table('suppliers')->where('tenant_id', $c->tenant->id)->where('public_id', $d['supplier'])->value('id');
            abort_unless($supplier, 404, 'Supplier not found.');
            $q->where('supplier_id', $supplier);
        }
        if (! empty($d['status'])) {
            $q->where('status', $d['status']);
        }
        if (! empty($d['q'])) {
            $term = addcslashes($d['q'], '%_\\');
            $q->where(fn ($s) => $s->where('number', 'like', "%$term%")->orWhere('reference', 'like', "%$term%"));
        }
        $page = $q->orderByDesc('id')->paginate(50);
        $rows = collect($page->items());
        $suppliers = DB::table('suppliers')->where('tenant_id', $c->tenant->id)->whereIn('id', $rows->pluck('supplier_id')->unique())->get(['id', 'public_id', 'name'])->keyBy('id');
        $branches = DB::table('branches')->where('tenant_id', $c->tenant->id)->whereIn('id', $rows->pluck('branch_id')->unique())->get(['id', 'public_id', 'name'])->keyBy('id');
        $totals = $this->totals($c, $rows->pluck('id')->all());
        $page->setCollection($rows->map(fn ($po) => [
            'public_id' => $po->public_id, 'number' => $po->number, 'status' => $po->status,
            'supplier' => ['public_id' => $suppliers[$po->supplier_id]->public_id, 'name' => $suppliers[$po->supplier_id]->name],
            'branch' => $branches[$po->branch_id]->name ?? null, 'branch_public_id' => $branches[$po->branch_id]->public_id ?? null,
            'expected_date' => $po->expected_date, 'reference' => $po->reference,
            'lines_count' => $totals[$po->id]['lines_count'] ?? 0, 'total_ordered' => $totals[$po->id]['total_ordered'] ?? '0.00', 'total_received_value' => $totals[$po->id]['total_received_value'] ?? '0.00',
            'created_at' => Carbon::parse($po->created_at, 'UTC')->toIso8601String(),
        ]));

        return $page;
    }

    public function show(string $order, TenantContext $c)
    {
        $po = $this->order($c, $order);
        abort_unless($this->canRead($c, $po->branch_id), 403, 'You do not have permission for this action.');
        app(Entitlements::class)->authorize($c->tenant->id, 'purchases');

        return $this->document($c, $po);
    }

    public function document(TenantContext $c, object $po): array
    {
        $supplier = DB::table('suppliers')->where('tenant_id', $c->tenant->id)->where('id', $po->supplier_id)->first(['public_id', 'name', 'phone']);
        $branch = DB::table('branches')->where('id', $po->branch_id)->first(['public_id', 'name']);
        $warehouse = DB::table('warehouses')->where('id', $po->warehouse_id)->first(['public_id', 'name']);
        $lines = DB::table('purchase_order_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')->where('l.tenant_id', $c->tenant->id)->where('l.purchase_order_id', $po->id)
            ->orderBy('l.position')->orderBy('l.id')->get(['l.public_id', 'l.quantity_ordered', 'l.unit_cost', 'l.quantity_received', 'p.public_id as product', 'p.name', 'p.sku']);
        $totals = $this->totals($c, [$po->id])[$po->id] ?? ['total_ordered' => '0.00', 'total_received_value' => '0.00'];

        return [
            'public_id' => $po->public_id, 'number' => $po->number, 'status' => $po->status, 'version' => (int) $po->version,
            'supplier' => ['public_id' => $supplier->public_id, 'name' => $supplier->name, 'phone' => $supplier->phone],
            'branch' => $branch?->name, 'branch_public_id' => $branch?->public_id, 'warehouse' => $warehouse?->name, 'warehouse_public_id' => $warehouse?->public_id,
            'reference' => $po->reference, 'expected_date' => $po->expected_date, 'note' => $po->note,
            'created_by' => DB::table('users')->where('id', $po->created_by)->value('name'),
            'cancel_reason' => $po->cancel_reason, 'cancelled_at' => $po->cancelled_at ? Carbon::parse($po->cancelled_at, 'UTC')->toIso8601String() : null,
            'created_at' => Carbon::parse($po->created_at, 'UTC')->toIso8601String(), 'updated_at' => Carbon::parse($po->updated_at, 'UTC')->toIso8601String(),
            'lines' => $lines->map(fn ($l) => [
                'public_id' => $l->public_id, 'product' => ['public_id' => $l->product, 'name' => $l->name, 'sku' => $l->sku],
                'quantity_ordered' => bcadd((string) $l->quantity_ordered, '0', 3), 'unit_cost' => bcadd((string) $l->unit_cost, '0', 4),
                'quantity_received' => bcadd((string) $l->quantity_received, '0', 3), 'line_total' => Decimal::multiply((string) $l->quantity_ordered, (string) $l->unit_cost, 2),
            ])->values()->all(),
            'total_ordered' => $totals['total_ordered'], 'total_received_value' => $totals['total_received_value'],
            'goods_receipts' => DB::table('goods_receipts')->where('tenant_id', $c->tenant->id)->where('purchase_order_id', $po->id)->orderBy('id')->get(['public_id', 'number', 'created_at'])
                ->map(fn ($g) => ['public_id' => $g->public_id, 'number' => $g->number, 'created_at' => Carbon::parse($g->created_at, 'UTC')->toIso8601String()])->values()->all(),
        ];
    }

    public function store(Request $r, TenantContext $c, OperationScope $scope)
    {
        $d = $r->validate($this->rules(true), self::MESSAGES);
        $b = $scope->branch($d['branch'], 'purchases.create');
        $w = $scope->warehouse($d['warehouse'], $b->id);
        app(Entitlements::class)->authorize($c->tenant->id, 'purchases');
        $payload = $d;
        unset($payload['idempotency_key']);
        $hash = SupplierLedger::hash(['kind' => 'purchase_order', 'payload' => $payload]);
        $replay = function () use ($c, $d, $hash) {
            $old = DB::table('purchase_orders')->where('tenant_id', $c->tenant->id)->where('idempotency_key', $d['idempotency_key'])->first();
            if ($old) {
                abort_unless(hash_equals($old->payload_hash, $hash) && (int) $old->created_by === $c->user->id, 409, 'Idempotency key is bound to a different purchase order.');
            }

            return $old;
        };
        try {
            $po = DB::transaction(function () use ($c, $d, $b, $w, $hash, $replay) {
                if ($old = $replay()) {
                    return $old;
                }
                [$supplier, $lines] = $this->resolve($c, $d);
                $uuid = (string) Str::uuid();
                // Date part follows the business day (tenant timezone), like sale receipts.
                $number = 'TP-PO-'.now($c->tenant->timezone ?: 'UTC')->format('ymd').'-'.strtoupper(str_replace('-', '', $uuid));
                $id = DB::table('purchase_orders')->insertGetId([
                    'tenant_id' => $c->tenant->id, 'public_id' => $uuid, 'number' => $number, 'supplier_id' => $supplier->id, 'branch_id' => $b->id, 'warehouse_id' => $w->id,
                    'status' => 'draft', 'reference' => $d['reference'] ?? null, 'expected_date' => $d['expected_date'] ?? null, 'note' => $d['note'] ?? null, 'version' => 1,
                    'created_by' => $c->user->id, 'idempotency_key' => $d['idempotency_key'], 'payload_hash' => $hash, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->writeLines($c->tenant->id, $id, $lines);
                Audit::record('purchase_order.created', $c->tenant->id, $uuid, ['supplier' => $supplier->public_id, 'lines' => count($lines)]);

                return DB::table('purchase_orders')->find($id);
            }, 3);
        } catch (QueryException $e) {
            $po = $replay();
            if (! $po) {
                throw $e;
            }
        }

        return response()->json($this->document($c, $po), 201);
    }

    public function update(Request $r, string $order, TenantContext $c, OperationScope $scope)
    {
        $d = $r->validate($this->rules(false), self::MESSAGES);
        $current = $this->order($c, $order);
        $c->authorize('purchases.create', $current->branch_id);
        $b = $scope->branch($d['branch'], 'purchases.create');
        $w = $scope->warehouse($d['warehouse'], $b->id);
        app(Entitlements::class)->authorize($c->tenant->id, 'purchases');

        $po = DB::transaction(function () use ($c, $d, $b, $w, $order) {
            $po = $this->order($c, $order, true);
            if ($po->status !== 'draft') {
                Decimal::fail('status', 'Only a draft order can be edited.');
            }
            abort_unless((int) $d['version'] === (int) $po->version, 409, 'Purchase order changed since you opened it. Reload before saving.');
            [$supplier, $lines] = $this->resolve($c, $d);
            DB::table('purchase_orders')->where('id', $po->id)->update([
                'supplier_id' => $supplier->id, 'branch_id' => $b->id, 'warehouse_id' => $w->id, 'reference' => $d['reference'] ?? null, 'expected_date' => $d['expected_date'] ?? null,
                'note' => $d['note'] ?? null, 'version' => $po->version + 1, 'updated_at' => now(),
            ]);
            // Nothing financial references a draft's lines yet, so they are replaced wholesale.
            DB::table('purchase_order_lines')->where('tenant_id', $c->tenant->id)->where('purchase_order_id', $po->id)->delete();
            $this->writeLines($c->tenant->id, $po->id, $lines);
            Audit::record('purchase_order.updated', $c->tenant->id, $po->public_id, ['version' => $po->version + 1]);

            return DB::table('purchase_orders')->find($po->id);
        }, 3);

        return $this->document($c, $po);
    }

    public function place(string $order, TenantContext $c)
    {
        $current = $this->order($c, $order);
        $c->authorize('purchases.create', $current->branch_id);
        app(Entitlements::class)->authorize($c->tenant->id, 'purchases');
        $po = DB::transaction(function () use ($c, $order) {
            $po = $this->order($c, $order, true);
            if ($po->status === 'ordered') {
                return $po; // Placing twice is a no-op.
            }
            if ($po->status !== 'draft') {
                Decimal::fail('status', 'Only a draft order can be placed.');
            }
            DB::table('purchase_orders')->where('id', $po->id)->update(['status' => 'ordered', 'version' => $po->version + 1, 'updated_at' => now()]);
            Audit::record('purchase_order.placed', $c->tenant->id, $po->public_id);

            return DB::table('purchase_orders')->find($po->id);
        }, 3);

        return $this->document($c, $po);
    }

    public function cancel(Request $r, string $order, TenantContext $c)
    {
        $d = $r->validate(['reason' => 'required|string|min:5|max:500'], ['reason.min' => 'Explain the cancellation in at least 5 characters.']);
        $current = $this->order($c, $order);
        $c->authorize('purchases.create', $current->branch_id);
        app(Entitlements::class)->authorize($c->tenant->id, 'purchases');
        $po = DB::transaction(function () use ($c, $d, $order) {
            $po = $this->order($c, $order, true);
            if (! in_array($po->status, ['draft', 'ordered', 'partially_received'], true)) {
                Decimal::fail('status', $po->status === 'cancelled' ? 'This order is already cancelled.' : 'A fully received order cannot be cancelled.');
            }
            // Goods already received against the order stand; only further receipts are blocked.
            DB::table('purchase_orders')->where('id', $po->id)->update(['status' => 'cancelled', 'cancel_reason' => trim($d['reason']), 'cancelled_at' => now(), 'version' => $po->version + 1, 'updated_at' => now()]);
            Audit::record('purchase_order.cancelled', $c->tenant->id, $po->public_id, ['from' => $po->status]);

            return DB::table('purchase_orders')->find($po->id);
        }, 3);

        return $this->document($c, $po);
    }
}
