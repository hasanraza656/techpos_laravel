<?php

namespace App\Http\Controllers\Api;

use App\Domain\Operations\ProductGroups;
use App\Http\Controllers\Controller;
use App\Services\Entitlements;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Product groups with variants; each variant is an ordinary product (see ProductGroups). */
final class ProductGroupController extends Controller
{
    public function show(Request $r, string $group, TenantContext $c, ProductGroups $groups)
    {
        abort_unless($c->allowsInAnyBranch('products.view'), 403, 'You do not have permission for this action.');
        $d = $r->validate(['warehouse' => 'nullable|uuid']);
        $row = DB::table('product_groups')->where('tenant_id', $c->tenant->id)->where('public_id', $group)->whereNull('deleted_at')->first();
        abort_unless($row, 404, 'Product group not found.');
        $warehouse = null;
        if (! empty($d['warehouse'])) {
            $warehouse = DB::table('warehouses')->where('tenant_id', $c->tenant->id)->where('public_id', $d['warehouse'])->first();
            abort_unless($warehouse, 404, 'Warehouse not found.');
            $c->authorize('products.view', $warehouse->branch_id);
        }

        return $groups->detail($c, $row, $warehouse);
    }

    public function store(Request $r, TenantContext $c, ProductGroups $groups)
    {
        $c->authorize('products.create');
        app(Entitlements::class)->authorize($c->tenant->id, 'inventory');
        $d = $r->validate(['name' => 'required|string|max:180', 'brand' => 'nullable|string|max:100', 'category' => 'nullable|uuid', 'idempotency_key' => 'required|uuid']
            + ProductGroups::optionRules() + ProductGroups::defaultRules(true) + ProductGroups::variantRules('variants', true));
        [$group] = $groups->create($c, $d);

        return response()->json($groups->detail($c, $group, null), 201);
    }

    public function update(Request $r, string $group, TenantContext $c, ProductGroups $groups)
    {
        $c->authorize('products.edit');
        app(Entitlements::class)->authorize($c->tenant->id, 'inventory');
        $d = $r->validate(['name' => 'required|string|max:180', 'brand' => 'sometimes|nullable|string|max:100', 'category' => 'sometimes|nullable|uuid', 'version' => 'required|integer|min:1',
            'archive_variants' => 'sometimes|array|max:'.ProductGroups::MAX_VARIANTS, 'archive_variants.*' => 'required|uuid']
            + ProductGroups::optionRules() + ProductGroups::defaultRules(false) + ProductGroups::variantRules('add_variants', false));

        return $groups->detail($c, $groups->update($c, $group, $d), null);
    }
}
