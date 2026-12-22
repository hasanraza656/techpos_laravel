<?php

namespace App\Http\Controllers\Api;

use App\Domain\Operations\Decimal;
use App\Domain\Operations\OperationScope;
use App\Domain\Operations\ProductBarcodes;
use App\Domain\Operations\ProductGroups;
use App\Domain\Operations\SerialNumbers;
use App\Http\Controllers\Controller;
use App\Services\Entitlements;
use App\Services\TenantMedia;
use App\Support\Audit;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function show(string $product, TenantContext $c)
    {
        abort_unless($c->allowsInAnyBranch('products.view'), 403, 'You do not have permission for this action.');
        $p = DB::table('products')->where('tenant_id', $c->tenant->id)->where('public_id', $product)->whereNull('deleted_at')->first();
        abort_unless($p, 404);
        $p->barcodes = DB::table('product_barcodes')->where('tenant_id', $c->tenant->id)->where('product_id', $p->id)->get(['barcode', 'quantity']);
        $p->image = TenantMedia::present(DB::table('tenant_media')->where('tenant_id', $c->tenant->id)->where('product_id', $p->id)->first());
        foreach ($p->barcodes as $barcode) {
            $barcode->quantity = bcadd((string) $barcode->quantity, '0', 3);
        }
        $p->category = $p->category_id ? DB::table('product_categories')->where('id', $p->category_id)->value('public_id') : null;
        if (! $c->allows('products.view_cost')) {
            unset($p->cost_price);
        }foreach (['selling_price' => 2, 'wholesale_price' => 2, 'cost_price' => 4, 'tax_rate' => 4, 'reorder_level' => 3] as $field => $scale) {
            if (isset($p->$field)) {
                $p->$field = bcadd((string) $p->$field, '0', $scale);
            }
        }$p->price_history = DB::table('product_price_history')->where('tenant_id', $c->tenant->id)->where('product_id', $p->id)->orderByDesc('id')->limit(30)->get(['old_price', 'new_price', 'created_at']);
        $p->plu = $p->plu === null ? null : (int) $p->plu;
        $p->track_expiry = (bool) $p->track_expiry;
        $p->warranty_months = $p->warranty_months === null ? null : (int) $p->warranty_months;
        // Variant products: their group (name and options) and option values; null for other products.
        $p->group = ProductGroups::summaries($c->tenant->id, [$p->group_id])->get($p->group_id);
        $p->variant_values = ProductGroups::presentValues($p->variant_values, $p->group['options'] ?? null);
        unset($p->id,$p->tenant_id,$p->category_id,$p->group_id,$p->variant_key);

        return $p;
    }

    public function index(Request $r, TenantContext $c, OperationScope $scope)
    {
        $d = $r->validate(['branch' => 'required|uuid', 'warehouse' => 'required|uuid', 'q' => 'nullable|string|max:180', 'barcode' => 'nullable|string|max:100', 'category' => 'nullable|uuid', 'group' => 'nullable|uuid', 'page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:100', 'include_inactive' => 'sometimes|boolean']);
        $b = $scope->branch($d['branch'], 'products.view');
        $w = $scope->warehouse($d['warehouse'], $b->id);
        app(Entitlements::class)->authorize($c->tenant->id, 'inventory');
        $q = DB::table('products as p')->leftJoin('stock_balances as sb', function ($join) use ($w) {
            $join->on('sb.product_id', '=', 'p.id')->on('sb.tenant_id', '=', 'p.tenant_id')->where('sb.warehouse_id', $w->id);
        })->leftJoin('product_categories as pc', 'pc.id', '=', 'p.category_id')->where('p.tenant_id', $c->tenant->id)->whereNull('p.deleted_at');
        if (! ($d['include_inactive'] ?? false)) {
            $q->where('p.active', true);
        } else {
            $c->authorize('products.edit');
        }
        if (! empty($d['barcode'])) {
            $q->whereExists(fn ($s) => $s->selectRaw('1')->from('product_barcodes as pb')->whereColumn('pb.product_id', 'p.id')->where('pb.tenant_id', $c->tenant->id)->where('pb.barcode', $d['barcode']));
        } elseif (! empty($d['q'])) {
            $term = addcslashes($d['q'], '%_\\');
            $q->where(function ($s) use ($term, $c) {
                $s->where('p.name', 'like', "%$term%")->orWhere('p.alternate_name', 'like', "%$term%")->orWhere('p.sku', 'like', "%$term%")->orWhere('p.brand', 'like', "%$term%")->orWhere('pc.name', 'like', "%$term%")->orWhereExists(fn ($s) => $s->selectRaw('1')->from('product_barcodes as pb')->whereColumn('pb.product_id', 'p.id')->where('pb.tenant_id', $c->tenant->id)->where('pb.barcode', 'like', "%$term%"));
            });
        }
        if (! empty($d['category'])) {
            $q->where('pc.public_id', $d['category']);
        }
        if (! empty($d['group'])) {
            $q->whereExists(fn ($s) => $s->selectRaw('1')->from('product_groups as g')->whereColumn('g.id', 'p.group_id')->where('g.tenant_id', $c->tenant->id)->where('g.public_id', $d['group']));
        }
        $fields = ['p.id', 'p.public_id', 'p.name', 'p.alternate_name', 'p.sku', 'p.brand', 'p.type', 'p.unit', 'p.selling_price', 'p.wholesale_price', 'p.tax_rate', 'p.tax_inclusive', 'p.track_stock', 'p.track_expiry', 'p.serial_tracking', 'p.warranty_months', 'p.warranty_note', 'p.plu', 'p.active', 'p.reorder_level', 'p.version', 'p.updated_at', 'p.group_id', 'p.variant_values', 'pc.public_id as category', 'pc.name as category_name', DB::raw('COALESCE(sb.quantity,0) as stock_quantity')];
        if ($c->allows('products.view_cost', $b->id)) {
            $fields[] = 'p.cost_price';
        }
        $page = $q->select($fields)->orderBy('p.name')->orderBy('p.id')->paginate($d['per_page'] ?? 50);
        $barcodes = DB::table('product_barcodes')->where('tenant_id', $c->tenant->id)->whereIn('product_id', $page->getCollection()->pluck('id'))->get()->groupBy('product_id');
        $media = DB::table('tenant_media')->where('tenant_id', $c->tenant->id)->whereIn('product_id', $page->getCollection()->pluck('id'))->get()->keyBy('product_id');
        $groups = ProductGroups::summaries($c->tenant->id, $page->getCollection()->pluck('group_id'));
        $page->getCollection()->transform(function ($p) use ($barcodes, $media, $groups) {
            $p->image = TenantMedia::present($media->get($p->id));
            $p->group = $p->group_id === null ? null : $groups->get($p->group_id);
            $p->variant_values = ProductGroups::presentValues($p->variant_values, $p->group['options'] ?? null);
            foreach (['selling_price' => 2, 'wholesale_price' => 2, 'tax_rate' => 4, 'reorder_level' => 3, 'stock_quantity' => 3, 'cost_price' => 4] as $f => $scale) {
                if (isset($p->$f)) {
                    $p->$f = bcadd((string) $p->$f, '0', $scale);
                }
            }foreach (['tax_inclusive', 'track_stock', 'track_expiry', 'active'] as $f) {
                $p->$f = (bool) $p->$f;
            }$p->plu = $p->plu === null ? null : (int) $p->plu;
            $p->warranty_months = $p->warranty_months === null ? null : (int) $p->warranty_months;
            $p->barcodes = ($barcodes->get($p->id) ?? collect())->map(fn ($b) => ['barcode' => $b->barcode, 'quantity' => bcadd((string) $b->quantity, '0', 3)])->values();
            unset($p->id, $p->group_id);

            return $p;
        });

        return $page;
    }

    public function categories(Request $r, TenantContext $c)
    {
        abort_unless($c->allowsInAnyBranch('products.view'), 403, 'You do not have permission for this action.');

        return DB::table('product_categories')->where('tenant_id', $c->tenant->id)->orderBy('name')->select('public_id', 'name')->get();
    }

    public function createCategory(Request $r, TenantContext $c)
    {
        $c->authorize('products.create');
        $d = $r->validate(['name' => ['required', 'string', 'max:120', Rule::unique('product_categories')->where('tenant_id', $c->tenant->id)]]);
        $uuid = (string) Str::uuid();
        DB::table('product_categories')->insert(['tenant_id' => $c->tenant->id, 'public_id' => $uuid, 'name' => $d['name'], 'created_at' => now(), 'updated_at' => now()]);
        Audit::record('category.created', $c->tenant->id, $uuid);

        return response()->json(['public_id' => $uuid, 'name' => $d['name']], 201);
    }

    public function save(Request $r, TenantContext $c, ?string $product = null)
    {
        $c->authorize($product ? 'products.edit' : 'products.create');
        app(Entitlements::class)->authorize($c->tenant->id, 'inventory');
        $d = $r->validate(['name' => 'required|string|max:180', 'sku' => 'required|string|max:80', 'alternate_name' => 'nullable|string|max:180', 'brand' => 'nullable|string|max:100', 'category' => 'nullable|uuid', 'description' => 'nullable|string|max:5000', 'type' => 'required|in:standard,weighted,service', 'unit' => 'required|string|max:30', 'cost_price' => $product ? 'sometimes|string' : 'required|string', 'selling_price' => 'required|string', 'wholesale_price' => 'nullable|string', 'tax_rate' => 'required|string', 'tax_inclusive' => 'required|boolean', 'reorder_level' => 'required|string', 'active' => 'required|boolean', 'version' => 'required_with:product|sometimes|integer|min:1',
            // Optional so older clients and CSV imports keep the stored values when they omit them.
            'plu' => 'sometimes|nullable|integer|min:1|max:'.ProductBarcodes::MAX_PLU, 'track_expiry' => 'sometimes|boolean',
            'serial_tracking' => 'sometimes|in:'.implode(',', SerialNumbers::MODES), 'warranty_months' => 'sometimes|nullable|integer|min:0|max:120', 'warranty_note' => 'sometimes|nullable|string|max:120',
            // Variant products: echoed back unchanged is fine; changes go through the product group endpoint.
            'group' => 'sometimes|nullable|uuid', 'variant_values' => 'sometimes|nullable|array',
            'barcodes' => 'present|array|max:20', 'barcodes.*' => 'array:barcode,quantity', 'barcodes.*.barcode' => 'required|string|max:100|distinct', 'barcodes.*.quantity' => 'required|string']);
        if (isset($d['cost_price'])) {
            $d['cost_price'] = Decimal::input($d['cost_price'], 4);
        }
        $d['selling_price'] = Decimal::input($d['selling_price']);
        if (isset($d['wholesale_price'])) {
            $d['wholesale_price'] = Decimal::input($d['wholesale_price']);
        }$d['tax_rate'] = Decimal::input($d['tax_rate'], 4);
        $d['reorder_level'] = Decimal::input($d['reorder_level'], 3);
        if (bccomp($d['tax_rate'], '100', 4) > 0) {
            Decimal::fail('tax_rate', 'Tax rate must be between 0 and 100.');
        }

        return DB::transaction(function () use ($d, $c, $product) {
            DB::table('tenants')->where('id', $c->tenant->id)->lockForUpdate()->first();
            $old = $product ? DB::table('products')->where('tenant_id', $c->tenant->id)->where('public_id', $product)->whereNull('deleted_at')->lockForUpdate()->first() : null;
            if ($product) {
                abort_unless($old, 404);
            }
            if ($old) {
                abort_unless(isset($d['version']) && (int) $d['version'] === (int) $old->version, 409, 'Product changed since you opened it. Reload before saving.');
            }
            $this->guardVariant($c, $d, $old);
            if (DB::table('products')->where('tenant_id', $c->tenant->id)->where('sku', $d['sku'])->when($old, fn ($q) => $q->where('id', '!=', $old->id))->exists()) {
                Decimal::fail('sku', 'This SKU already exists.');
            }
            if ($d['active'] && (! $old || ! $old->active)) {
                app(Entitlements::class)->assertLimit($c->tenant->id, 'active_skus', DB::table('products')->where('tenant_id', $c->tenant->id)->where('active', true)->whereNull('deleted_at')->count());
            }
            if ($old && ! isset($d['cost_price'])) {
                $d['cost_price'] = bcadd((string) $old->cost_price, '0', 4);
            }
            if (! $old || bccomp($d['cost_price'], $old->cost_price, 4) !== 0) {
                $c->authorize('products.view_cost');
            }
            if ($old && (bccomp($d['selling_price'], $old->selling_price, 2) !== 0 || ($d['wholesale_price'] ?? null) !== ($old->wholesale_price === null ? null : bcadd((string) $old->wholesale_price, '0', 2)))) {
                $c->authorize('products.change_price');
            }
            if (bccomp($d['tax_rate'], $old?->tax_rate ?? '0', 4) !== 0 || $d['tax_inclusive'] !== ((bool) ($old?->tax_inclusive ?? false))) {
                $c->authorize('settings.tax');
            }
            if ($old && $d['type'] !== $old->type && DB::table('inventory_movements')->where('tenant_id', $c->tenant->id)->where('product_id', $old->id)->exists()) {
                Decimal::fail('type', 'Products with stock history cannot change stock type.');
            }
            // PLU only means something for weighted products (scale barcodes); it is dropped when a
            // product stops being weighted and rejected when sent for any other type.
            if (array_key_exists('plu', $d) && $d['plu'] !== null && $d['type'] !== 'weighted') {
                Decimal::fail('plu', 'Only weighted products can have a PLU.');
            }
            $plu = $d['type'] === 'weighted' ? (array_key_exists('plu', $d) ? $d['plu'] : $old?->plu) : null;
            $plu = $plu === null ? null : (int) $plu;
            if ($plu !== null && DB::table('products')->where('tenant_id', $c->tenant->id)->where('plu', $plu)->when($old, fn ($q) => $q->where('id', '!=', $old->id))->exists()) {
                Decimal::fail('plu', 'This PLU is already used by another product.');
            }
            $trackExpiry = $d['type'] !== 'service' && (array_key_exists('track_expiry', $d) ? filter_var($d['track_expiry'], FILTER_VALIDATE_BOOLEAN) : (bool) ($old?->track_expiry ?? false));
            // IMEI / serial tracking: whole-unit stock products only, dropped when a product stops
            // being one (like the PLU). The mode can only change while the product has no stock.
            $sentTracking = isset($d['serial_tracking']) && $d['serial_tracking'] !== '' ? $d['serial_tracking'] : null;
            $tracking = $sentTracking ?? ($old?->serial_tracking ?? 'none');
            if ($d['type'] !== 'standard') {
                if ($sentTracking !== null && $sentTracking !== 'none') {
                    Decimal::fail('serial_tracking', 'Only whole-unit stock products can track serial numbers or IMEIs.');
                }
                $tracking = 'none';
            }
            if ($old && $tracking !== ($old->serial_tracking ?? 'none') && ! SerialNumbers::canChangeMode($c->tenant->id, $old->id)) {
                Decimal::fail('serial_tracking', 'Serial / IMEI tracking can only be changed while this product has no stock. Remove its stock first.');
            }
            // Warranty: omitted keeps the stored values (older clients, CSV imports without the columns).
            $warrantyMonths = array_key_exists('warranty_months', $d)
                ? ($d['warranty_months'] === null || $d['warranty_months'] === '' ? null : (int) $d['warranty_months'])
                : ($old?->warranty_months === null ? null : (int) $old->warranty_months);
            $warrantyNote = array_key_exists('warranty_note', $d) ? (trim((string) $d['warranty_note']) === '' ? null : trim((string) $d['warranty_note'])) : $old?->warranty_note;
            $category = null;
            if (! empty($d['category'])) {
                $category = DB::table('product_categories')->where('tenant_id', $c->tenant->id)->where('public_id', $d['category'])->value('id');
                abort_unless($category, 404);
            }
            foreach ($d['barcodes'] as $barcode) {
                $qty = Decimal::input($barcode['quantity'], 3);
                if (bccomp($qty, '0', 3) <= 0) {
                    Decimal::fail('barcodes', 'Barcode multiplier must be positive.');
                }if (DB::table('product_barcodes')->where('tenant_id', $c->tenant->id)->where('barcode', $barcode['barcode'])->when($old, fn ($q) => $q->where('product_id', '!=', $old->id))->exists()) {
                    Decimal::fail('barcodes', 'A barcode already belongs to another product.');
                }
            }
            $row = $d;
            unset($row['barcodes'],$row['category'],$row['group'],$row['variant_values']);
            $row['category_id'] = $category;
            $row['track_stock'] = $d['type'] !== 'service';
            $row['plu'] = $plu;
            $row['track_expiry'] = $trackExpiry;
            $row['serial_tracking'] = $tracking;
            $row['warranty_months'] = $warrantyMonths;
            $row['warranty_note'] = $warrantyNote;
            $row['version'] = ($old?->version ?? 0) + 1;
            $row['updated_at'] = now();
            if ($old) {
                $id = $old->id;
                DB::table('products')->where('id', $id)->update($row);
            } else {
                $row += ['tenant_id' => $c->tenant->id, 'public_id' => (string) Str::uuid(), 'created_at' => now()];
                $id = DB::table('products')->insertGetId($row);
            }
            DB::table('product_barcodes')->where('tenant_id', $c->tenant->id)->where('product_id', $id)->delete();
            foreach ($d['barcodes'] as $b) {
                DB::table('product_barcodes')->insert(['tenant_id' => $c->tenant->id, 'product_id' => $id, 'barcode' => $b['barcode'], 'quantity' => Decimal::input($b['quantity'], 3)]);
            }
            if (! $old || bccomp($old->selling_price, $d['selling_price'], 2) !== 0) {
                DB::table('product_price_history')->insert(['tenant_id' => $c->tenant->id, 'product_id' => $id, 'user_id' => $c->user->id, 'old_price' => $old?->selling_price, 'new_price' => $d['selling_price'], 'created_at' => now()]);
            }$saved = DB::table('products')->find($id);
            Audit::record('product.saved', $c->tenant->id, $saved->public_id, ['version' => $saved->version]);

            return response()->json(['public_id' => $saved->public_id, 'version' => $saved->version], $old ? 200 : 201);
        }, 3);
    }

    /**
     * A variant keeps its group and option values on product saves (sending them back unchanged is
     * fine); creating variants or changing their values goes through the product group endpoints.
     */
    private function guardVariant(TenantContext $c, array $d, ?object $old): void
    {
        $sentGroup = $d['group'] ?? null;
        $sentValues = $d['variant_values'] ?? null;
        if (! $old || $old->group_id === null) {
            if ($sentGroup !== null || $sentValues) {
                Decimal::fail('variant_values', 'Variants are created from a product group (product with variants).');
            }

            return;
        }
        $group = DB::table('product_groups')->where('tenant_id', $c->tenant->id)->where('id', $old->group_id)->first(['public_id', 'options']);
        if (array_key_exists('group', $d) && $sentGroup !== $group->public_id) {
            Decimal::fail('group', 'A variant cannot be moved to another group.');
        }
        $stored = ProductGroups::decode($old->variant_values) ?? [];
        if (array_key_exists('variant_values', $d) && ! ProductGroups::sameValues($sentValues ?? [], $stored)) {
            Decimal::fail('variant_values', 'Variant options can only be changed from the product group.');
        }
        if ($d['active'] && ! $old->active && ! ProductGroups::offered(ProductGroups::decode($group->options), $stored)) {
            Decimal::fail('active', 'This variant uses an option value that was removed from its group. Add the value back to the group first.');
        }
    }

    /** In-store barcodes (and scale PLUs for weighted products) for label printing. */
    public function generateBarcodes(Request $r, TenantContext $c, ProductBarcodes $barcodes)
    {
        $c->authorize('products.edit');
        app(Entitlements::class)->authorize($c->tenant->id, 'inventory');
        $d = $r->validate(['products' => 'required|array|min:1|max:500', 'products.*' => 'required|uuid'], ['products.max' => 'Generate barcodes for at most 500 products at a time.']);
        // Checked here rather than with `distinct`, which is quadratic on 500 items.
        if (count(array_unique($d['products'])) !== count($d['products'])) {
            Decimal::fail('products', 'Each product can appear only once.');
        }

        return ['results' => $barcodes->generate($c, array_values($d['products']))];
    }
}
