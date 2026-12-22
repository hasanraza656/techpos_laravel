<?php

namespace App\Domain\Operations;

use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OperationScope
{
    public function __construct(public TenantContext $context) {}

    public function branch(string $uuid, string $permission): object
    {
        $b = DB::table('branches')->where('tenant_id', $this->context->tenant->id)->where('public_id', $uuid)->whereNull('deleted_at')->first();
        abort_unless($b, 404, 'Branch not found.');
        $this->context->authorize($permission, $b->id);

        return $b;
    }

    /**
     * Branch ids in which any of the permissions is granted, for filtering branch-bound lists.
     * Null means no restriction (the owner, or a tenant-wide grant); an empty array means none.
     */
    public function branchIds(array $permissions): ?array
    {
        if ($this->context->owner) {
            return null;
        }
        $grants = DB::table('user_role_assignments as a')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'a.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('a.tenant_id', $this->context->tenant->id)->where('a.user_id', $this->context->user->id)->whereIn('p.key', $permissions)
            ->pluck('a.branch_id');
        if ($grants->contains(fn ($id) => $id === null)) {
            return null;
        }

        return $grants->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function warehouse(string $uuid, int $branch): object
    {
        $w = DB::table('warehouses')->where('tenant_id', $this->context->tenant->id)->where('branch_id', $branch)->where('public_id', $uuid)->first();
        abort_unless($w, 404, 'Warehouse not found in this branch.');

        return $w;
    }

    public function defaults(int $tenantId, int $branchId): void
    {
        foreach (['warehouses' => 'Main stockroom', 'registers' => 'Register 1'] as $table => $name) {
            if (! DB::table($table)->where('tenant_id', $tenantId)->where('branch_id', $branchId)->exists()) {
                DB::table($table)->insert(['tenant_id' => $tenantId, 'branch_id' => $branchId, 'public_id' => (string) Str::uuid(), 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}
