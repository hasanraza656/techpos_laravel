<?php

namespace App\Http\Controllers\Api;

use App\Domain\Operations\Decimal;
use App\Domain\Operations\ExpiryLots;
use App\Domain\Operations\OperationScope;
use App\Http\Controllers\Controller;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * IMEI / serial numbers: the cashier's picker of units in stock, and the lookup of one unit
 * (where it is, who bought it, its warranty and its history).
 */
class SerialController extends Controller
{
    private const PICKER_LIMIT = 200;

    private const LOOKUP_LIMIT = 20;

    private static function like(string $value): string
    {
        return addcslashes($value, '%_\\');
    }

    private static function iso(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->toIso8601String();
    }

    /** In-stock serials of one warehouse (optionally one product, optionally containing `q`). */
    public function available(Request $r, TenantContext $c)
    {
        $d = $r->validate(['warehouse' => 'required|uuid', 'product' => 'nullable|uuid', 'q' => 'nullable|string|max:60']);
        $w = DB::table('warehouses')->where('tenant_id', $c->tenant->id)->where('public_id', $d['warehouse'])->first();
        abort_unless($w, 404, 'Warehouse not found.');
        abort_unless(DB::table('branches')->where('id', $w->branch_id)->whereNull('deleted_at')->exists(), 404, 'Warehouse not found.');
        abort_unless($c->allows('sales.create', $w->branch_id) || $c->allows('inventory.view', $w->branch_id), 403, 'You do not have permission for this action.');
        $q = DB::table('product_serials as s')->join('products as p', 'p.id', '=', 's.product_id')
            ->where('s.tenant_id', $c->tenant->id)->where('s.status', 'in_stock')->where('s.warehouse_id', $w->id)->whereNull('p.deleted_at');
        if (! empty($d['product'])) {
            $product = DB::table('products')->where('tenant_id', $c->tenant->id)->where('public_id', $d['product'])->whereNull('deleted_at')->first();
            abort_unless($product, 404, 'Product not found.');
            $q->where('s.product_id', $product->id);
        }
        $term = isset($d['q']) ? mb_strtoupper(trim($d['q'])) : '';
        if ($term !== '') {
            $digits = preg_replace('/\D+/', '', $term);
            $q->where(function ($s) use ($term, $digits) {
                $s->where('s.serial', 'like', '%'.self::like($term).'%');
                if ($digits !== '' && $digits !== $term) {
                    $s->orWhere('s.serial', 'like', '%'.self::like($digits).'%');
                }
            });
        }
        $rows = $q->orderBy('s.id')->limit(self::PICKER_LIMIT)
            ->get(['s.public_id', 's.serial', 's.received_at', 'p.public_id as product_public_id', 'p.name', 'p.sku', 'p.serial_tracking', 'p.warranty_months', 'p.warranty_note']);

        return ['data' => $rows->map(fn ($s) => [
            'public_id' => $s->public_id, 'serial' => $s->serial, 'received_at' => self::iso($s->received_at),
            'product' => ['public_id' => $s->product_public_id, 'name' => $s->name, 'sku' => $s->sku, 'serial_tracking' => $s->serial_tracking,
                'warranty_months' => $s->warranty_months === null ? null : (int) $s->warranty_months, 'warranty_note' => $s->warranty_note],
        ])->values()->all()];
    }

    /** Find units by full serial / IMEI or its ending (at least 5 characters). */
    public function lookup(Request $r, TenantContext $c, OperationScope $scope)
    {
        $d = $r->validate(['q' => 'required|string|min:5|max:60']);
        $allowed = $scope->branchIds(['sales.view', 'inventory.view']);
        abort_if($allowed === [], 403, 'You do not have permission for this action.');
        $term = mb_strtoupper(preg_replace('/\s+/u', ' ', trim($d['q'])));
        if (mb_strlen($term) < 5) {
            Decimal::fail('q', 'Enter at least 5 characters of the serial number or IMEI.');
        }
        $digits = preg_replace('/\D+/', '', $term);
        $terms = array_values(array_unique(array_filter([$term, strlen($digits) >= 5 ? $digits : null])));
        $base = fn () => DB::table('product_serials as s')->join('products as p', 'p.id', '=', 's.product_id')->where('s.tenant_id', $c->tenant->id)
            ->when($allowed !== null, fn ($q) => $q->whereIn('s.branch_id', $allowed))
            ->select(['s.*', 'p.public_id as product_public_id', 'p.name as product_name', 'p.sku as product_sku', 'p.serial_tracking', 'p.warranty_months as product_warranty_months', 'p.warranty_note as product_warranty_note']);
        // Exact matches first, then serials ending with what was typed.
        $exact = $base()->whereIn('s.serial', $terms)->orderByDesc('s.id')->limit(self::LOOKUP_LIMIT)->get();
        $ending = $base()->where(function ($q) use ($terms) {
            foreach ($terms as $t) {
                $q->orWhere('s.serial', 'like', '%'.self::like($t));
            }
        })->whereNotIn('s.id', $exact->pluck('id'))->orderByDesc('s.id')->limit(self::LOOKUP_LIMIT)->get();
        $rows = $exact->concat($ending)->take(self::LOOKUP_LIMIT)->values();
        if ($rows->isEmpty()) {
            return ['data' => []];
        }

        $warehouses = DB::table('warehouses')->where('tenant_id', $c->tenant->id)->pluck('name', 'id');
        $sales = DB::table('sales')->where('tenant_id', $c->tenant->id)->whereIn('id', $rows->pluck('sale_id')->filter()->unique())->get()->keyBy('id');
        $lines = DB::table('sale_lines')->where('tenant_id', $c->tenant->id)->whereIn('id', $rows->pluck('sale_line_id')->filter()->unique())->get(['id', 'warranty_months', 'warranty_note'])->keyBy('id');
        $customers = DB::table('customers')->where('tenant_id', $c->tenant->id)->whereIn('id', $sales->pluck('customer_id')->filter()->unique())->pluck('name', 'id');
        $events = DB::table('product_serial_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')->where('e.tenant_id', $c->tenant->id)
            ->whereIn('e.product_serial_id', $rows->pluck('id'))->orderBy('e.id')->get(['e.*', 'u.name as user_name']);
        $sources = $events->groupBy('source_type')->map(fn ($g) => $g->pluck('source_id')->filter()->unique()->values()->all());
        $references = [
            'goods_receipt' => DB::table('goods_receipts')->where('tenant_id', $c->tenant->id)->whereIn('public_id', $sources->get('goods_receipt', []))->pluck('number', 'public_id'),
            'sale' => DB::table('sales')->where('tenant_id', $c->tenant->id)->whereIn('public_id', $sources->get('sale', []))->pluck('receipt_number', 'public_id'),
            'sale_return' => DB::table('sale_returns')->where('tenant_id', $c->tenant->id)->whereIn('public_id', $sources->get('sale_return', []))->pluck('receipt_number', 'public_id'),
        ];
        $users = DB::table('users')->whereIn('id', $sales->pluck('cashier_id')->unique())->pluck('name', 'id');
        $today = ExpiryLots::today($c->tenant);
        $events = $events->groupBy('product_serial_id');

        return ['data' => $rows->map(function ($s) use ($warehouses, $sales, $lines, $customers, $events, $references, $users, $today) {
            $sale = $s->status === 'sold' && $s->sale_id ? $sales->get($s->sale_id) : null;
            $line = $sale && $s->sale_line_id ? $lines->get($s->sale_line_id) : null;
            if ($sale) {
                $months = $line?->warranty_months === null ? null : (int) $line->warranty_months;
                $note = $line?->warranty_note;
                $ends = $s->warranty_ends_at === null ? null : substr((string) $s->warranty_ends_at, 0, 10);
            } else {
                // Not sold: the product's current warranty, which starts when the unit is sold.
                $months = $s->product_warranty_months === null ? null : (int) $s->product_warranty_months;
                $note = $s->product_warranty_note;
                $ends = null;
            }
            $daysLeft = $ends === null ? null : ExpiryLots::daysLeft($ends, $today);

            return [
                'public_id' => $s->public_id,
                'serial' => $s->serial,
                'product' => ['public_id' => $s->product_public_id, 'name' => $s->product_name, 'sku' => $s->product_sku, 'serial_tracking' => $s->serial_tracking],
                'status' => $s->status,
                'warehouse' => $s->status === 'in_stock' && $s->warehouse_id ? ($warehouses[$s->warehouse_id] ?? null) : null,
                'sale' => $sale ? [
                    'public_id' => $sale->public_id, 'receipt_number' => $sale->receipt_number, 'finalized_at' => self::iso($sale->finalized_at),
                    'customer' => $sale->customer_id ? ($customers[$sale->customer_id] ?? null) : null, 'cashier' => $users[$sale->cashier_id] ?? null,
                ] : null,
                'warranty' => ['months' => $months, 'note' => $note, 'ends_at' => $ends, 'status' => $daysLeft === null ? 'none' : ($daysLeft >= 0 ? 'active' : 'expired'), 'days_left' => $daysLeft],
                'events' => ($events->get($s->id) ?? collect())->map(fn ($e) => [
                    'type' => $e->type, 'at' => self::iso($e->created_at), 'source_type' => $e->source_type, 'source_id' => $e->source_id,
                    'reference' => isset($references[$e->source_type]) ? ($references[$e->source_type][$e->source_id] ?? null) : null,
                    'warehouse' => $e->warehouse_id ? ($warehouses[$e->warehouse_id] ?? null) : null,
                    'user' => $e->user_name, 'note' => $e->note,
                ])->values()->all(),
            ];
        })->values()->all()];
    }
}
