<?php

namespace App\Http\Controllers\Api;

use App\Domain\Operations\Decimal;
use App\Domain\Operations\ExpiryLots;
use App\Domain\Operations\OperationScope;
use App\Http\Controllers\Controller;
use App\Services\Entitlements;
use App\Services\InventorySettings;
use App\Support\Audit;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Expiry dates (basic): the list of stock that has expired or expires soon, a lightweight alert
 * feed for the cashier, and recording an expiry date for stock already on the shelf. Remaining
 * quantities are derived FEFO from on-hand (see ExpiryLots). Gated by the inventory module.
 */
class ExpiryController extends Controller
{
    private const PER_PAGE = 50;

    public function __construct(private ExpiryLots $lots) {}

    private function branch(TenantContext $c, string $uuid, array $permissions): object
    {
        $b = DB::table('branches')->where('tenant_id', $c->tenant->id)->where('public_id', $uuid)->whereNull('deleted_at')->first();
        abort_unless($b, 404, 'Branch not found.');
        abort_unless(collect($permissions)->contains(fn ($p) => $c->allows($p, $b->id)), 403, 'You do not have permission for this action.');
        app(Entitlements::class)->authorize($c->tenant->id, 'inventory');

        return $b;
    }

    public function index(Request $r, TenantContext $c, OperationScope $scope)
    {
        $d = $r->validate(['branch' => 'required|uuid', 'warehouse' => 'nullable|uuid', 'status' => 'nullable|in:expired,expiring,all', 'page' => 'sometimes|integer|min:1']);
        $b = $this->branch($c, $d['branch'], ['inventory.view', 'products.view']);
        $warehouses = empty($d['warehouse'])
            ? DB::table('warehouses')->where('tenant_id', $c->tenant->id)->where('branch_id', $b->id)->get()
            : collect([$scope->warehouse($d['warehouse'], $b->id)]);
        $warehouses = $warehouses->keyBy('id');
        $rows = $this->lots->withStatus($c->tenant, $this->lots->open($c->tenant->id, $warehouses->keys()->all()));
        $summary = ['expired' => $rows->where('status', 'expired')->count(), 'expiring' => $rows->where('status', 'expiring')->count(), 'warning_days' => InventorySettings::warningDays($c->tenant)];
        $status = $d['status'] ?? 'all';
        if ($status !== 'all') {
            $rows = $rows->where('status', $status)->values();
        }
        $page = LengthAwarePaginator::resolveCurrentPage();
        $slice = $rows->forPage($page, self::PER_PAGE)->values();
        $products = DB::table('products')->where('tenant_id', $c->tenant->id)->whereIn('id', $slice->pluck('product_id')->unique())->get(['id', 'public_id', 'name', 'sku', 'unit', 'type'])->keyBy('id');
        $cost = $c->allows('products.view_cost', $b->id);
        $data = $slice->map(fn ($lot) => [
            'product' => ['public_id' => $products[$lot->product_id]->public_id, 'name' => $products[$lot->product_id]->name, 'sku' => $products[$lot->product_id]->sku, 'unit' => $products[$lot->product_id]->unit, 'type' => $products[$lot->product_id]->type],
            'warehouse' => ['public_id' => $warehouses[$lot->warehouse_id]->public_id, 'name' => $warehouses[$lot->warehouse_id]->name],
            'lot' => $lot->public_id,
            'expiry_date' => $lot->expiry_date,
            'days_left' => $lot->days_left,
            'status' => $lot->status,
            'remaining_quantity' => $lot->remaining,
            'value' => $cost ? ExpiryLots::value($lot) : null,
        ]);
        $paginator = new LengthAwarePaginator($data, $rows->count(), self::PER_PAGE, $page, ['path' => $r->url(), 'query' => $r->query()]);

        return $paginator->toArray() + ['summary' => $summary];
    }

    public function alerts(Request $r, TenantContext $c)
    {
        $d = $r->validate(['warehouse' => 'required|uuid']);
        $w = DB::table('warehouses')->where('tenant_id', $c->tenant->id)->where('public_id', $d['warehouse'])->first();
        abort_unless($w, 404, 'Warehouse not found.');
        $b = DB::table('branches')->where('tenant_id', $c->tenant->id)->where('id', $w->branch_id)->whereNull('deleted_at')->first();
        abort_unless($b, 404, 'Warehouse not found.');
        // The cashier sees these badges, so selling there is enough.
        $this->branch($c, $b->public_id, ['sales.create', 'products.view', 'inventory.view']);
        $rows = $this->lots->withStatus($c->tenant, $this->lots->open($c->tenant->id, [$w->id]));
        // withStatus() sorts soonest first, so the first lot per product is its earliest expiry.
        $earliest = $rows->unique('product_id')->filter(fn ($lot) => $lot->status !== 'ok')->values();
        $products = DB::table('products')->where('tenant_id', $c->tenant->id)->whereIn('id', $earliest->pluck('product_id'))->pluck('public_id', 'id');

        return $earliest->map(fn ($lot) => ['product' => $products[$lot->product_id], 'status' => $lot->status, 'expiry_date' => $lot->expiry_date])->values();
    }

    /** Records an expiry date for stock already on the shelf. No stock movement. */
    public function store(Request $r, TenantContext $c, OperationScope $scope)
    {
        $d = $r->validate([
            'branch' => 'required|uuid', 'warehouse' => 'required|uuid', 'product' => 'required|uuid',
            'quantity' => ['required', 'string', 'regex:/^\d{1,10}(?:\.\d{1,3})?$/'], 'expiry_date' => ExpiryLots::dateRules($c->tenant, true),
            'note' => 'nullable|string|max:255', 'idempotency_key' => 'required|uuid',
        ], ['quantity.regex' => 'Quantity must be a positive number with at most 3 decimal places.', 'expiry_date.after_or_equal' => 'This expiry date is too far in the past.']);
        $b = $scope->branch($d['branch'], 'inventory.adjust');
        $w = $scope->warehouse($d['warehouse'], $b->id);
        app(Entitlements::class)->authorize($c->tenant->id, 'inventory');
        $qty = Decimal::input($d['quantity'], 3);
        if (bccomp($qty, '0', 3) <= 0) {
            Decimal::fail('quantity', 'Quantity must be positive.');
        }
        $note = isset($d['note']) && trim($d['note']) !== '' ? trim($d['note']) : null;
        $key = $d['idempotency_key'];
        $replay = function () use ($c, $key, $w, $qty, $d, $note) {
            $old = DB::table('stock_expiry_lots')->where('tenant_id', $c->tenant->id)->where('source_type', 'manual')->where('source_id', $key)->first();
            if ($old) {
                $product = DB::table('products')->where('id', $old->product_id)->value('public_id');
                abort_unless((int) $old->warehouse_id === (int) $w->id && $product === $d['product'] && bccomp((string) $old->quantity, $qty, 3) === 0
                    && substr((string) $old->expiry_date, 0, 10) === $d['expiry_date'] && $old->note === $note && (int) $old->created_by === $c->user->id, 409, 'Idempotency key was used for different details.');
            }

            return $old;
        };

        try {
            [$lot, $created] = DB::transaction(function () use ($c, $d, $b, $w, $qty, $note, $key, $replay) {
                DB::table('branches')->where('id', $b->id)->lockForUpdate()->first();
                if ($old = $replay()) {
                    return [$old, false];
                }
                $p = DB::table('products')->where('tenant_id', $c->tenant->id)->where('public_id', $d['product'])->whereNull('deleted_at')->first();
                abort_unless($p, 404, 'Product not found.');
                if (! $p->track_stock) {
                    Decimal::fail('product', 'A non-stock service cannot have expiry dates.');
                }
                if ($p->type === 'standard' && bccomp($qty, bcdiv($qty, '1', 0), 3) !== 0) {
                    Decimal::fail('quantity', 'This product requires whole units.');
                }
                $lot = $this->lots->record($c->tenant->id, $b->id, $w->id, $p, $qty, $d['expiry_date'], 'manual', $key, $c->user->id, $note);
                Audit::record('inventory.expiry_recorded', $c->tenant->id, $lot->public_id, ['product' => $p->public_id, 'quantity' => $qty, 'expiry_date' => $d['expiry_date']]);

                return [$lot, true];
            }, 3);
        } catch (QueryException $e) {
            $lot = $replay();
            if (! $lot) {
                throw $e;
            }
            $created = false;
        }

        return response()->json($this->document($c, $lot), $created ? 201 : 200);
    }

    private function document(TenantContext $c, object $lot): array
    {
        $p = DB::table('products')->where('id', $lot->product_id)->first(['public_id', 'name', 'sku', 'unit', 'type']);

        return [
            'public_id' => $lot->public_id,
            'product' => ['public_id' => $p->public_id, 'name' => $p->name, 'sku' => $p->sku, 'unit' => $p->unit, 'type' => $p->type],
            'branch' => DB::table('branches')->where('id', $lot->branch_id)->value('public_id'),
            'warehouse' => DB::table('warehouses')->where('id', $lot->warehouse_id)->value('public_id'),
            'expiry_date' => substr((string) $lot->expiry_date, 0, 10),
            'quantity' => bcadd((string) $lot->quantity, '0', 3),
            'source_type' => $lot->source_type,
            'note' => $lot->note,
            'created_at' => Carbon::parse($lot->created_at, 'UTC')->toIso8601String(),
        ];
    }
}
