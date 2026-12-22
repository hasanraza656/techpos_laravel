<?php

namespace App\Http\Controllers\Api;

use App\Domain\Operations\Decimal;
use App\Domain\Operations\OperationScope;
use App\Http\Controllers\Controller;
use App\Services\Entitlements;
use App\Support\Audit;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Settings → Branches & registers: edit a branch (name/address/phone), soft delete an unused
 * branch, and manage its registers (tills) and warehouses (stockrooms). Branch creation stays in
 * TenantController::branches. Writes need branches.manage, granted tenant-wide or in that branch.
 */
final class BranchSettingsController extends Controller
{
    /**
     * Tables whose rows are operating history of a branch. A branch with any of them, or with
     * stock on hand, is kept: deleting it would orphan receipts, ledgers and stock.
     */
    private const HISTORY = ['sales', 'sale_returns', 'exchanges', 'register_shifts', 'inventory_movements', 'purchase_orders', 'goods_receipts',
        'stock_counts', 'repair_tickets', 'customer_ledger', 'supplier_ledger', 'stock_expiry_lots', 'product_serials'];

    public function __construct(private TenantContext $c, private OperationScope $scope, private Entitlements $e) {}

    private function branchRules(): array
    {
        return ['name' => 'required|string|max:150', 'address' => 'nullable|string|max:255', 'phone' => 'nullable|string|max:30'];
    }

    private function presentBranch(object $b): array
    {
        return ['public_id' => $b->public_id, 'name' => $b->name, 'address' => $b->address, 'phone' => $b->phone];
    }

    /** Reading a branch's registers/warehouses: branches.manage or branches.view in that branch. */
    private function readable(string $branch): object
    {
        $b = DB::table('branches')->where('tenant_id', $this->c->tenant->id)->where('public_id', $branch)->whereNull('deleted_at')->first();
        abort_unless($b, 404, 'Branch not found.');
        abort_unless($this->c->allows('branches.manage', $b->id) || $this->c->allows('branches.view', $b->id), 403, 'You do not have permission for this action.');

        return $b;
    }

    /** Lower-cased duplicate check within one branch, so two tills/stockrooms are never confused. */
    private function assertUniqueName(string $table, int $branchId, string $name, ?int $exceptId = null): void
    {
        $taken = DB::table($table)->where('tenant_id', $this->c->tenant->id)->where('branch_id', $branchId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
        if ($taken) {
            Decimal::fail('name', $table === 'registers' ? 'This branch already has a register with this name.' : 'This branch already has a stockroom with this name.');
        }
    }

    /** Active registers / all warehouses in live branches: what the plan limits count. */
    private function used(string $table): int
    {
        return DB::table($table.' as x')->join('branches as b', 'b.id', '=', 'x.branch_id')->where('x.tenant_id', $this->c->tenant->id)->whereNull('b.deleted_at')
            ->when($table === 'registers', fn ($q) => $q->where('x.active', true))->count();
    }

    private function limit(string $key): ?int
    {
        $limits = $this->e->plan($this->c->tenant->id)->limits ?? [];

        return array_key_exists($key, $limits) ? (int) $limits[$key] : null;
    }

    public function updateBranch(Request $r, string $branch)
    {
        $b = $this->scope->branch($branch, 'branches.manage');
        $data = $r->validate($this->branchRules());
        $data += ['address' => $b->address, 'phone' => $b->phone];
        $changed = array_keys(array_filter($data, fn ($v, $k) => $v !== $b->$k, ARRAY_FILTER_USE_BOTH));
        if ($changed) {
            DB::table('branches')->where('id', $b->id)->update($data + ['updated_at' => now()]);
            Audit::record('branch.updated', $this->c->tenant->id, $b->public_id, ['fields' => $changed]);
        }

        return $this->presentBranch(DB::table('branches')->find($b->id));
    }

    public function deleteBranch(string $branch)
    {
        // Removing a branch affects the whole business: tenant-wide grant only.
        $this->c->authorize('branches.manage');

        return DB::transaction(function () use ($branch) {
            DB::table('tenants')->where('id', $this->c->tenant->id)->lockForUpdate()->first();
            $b = DB::table('branches')->where('tenant_id', $this->c->tenant->id)->where('public_id', $branch)->whereNull('deleted_at')->first();
            abort_unless($b, 404, 'Branch not found.');
            if (DB::table('branches')->where('tenant_id', $this->c->tenant->id)->whereNull('deleted_at')->count() <= 1) {
                Decimal::fail('branch', 'A business needs at least one branch.');
            }
            $used = collect(self::HISTORY)->contains(fn ($t) => DB::table($t)->where('tenant_id', $this->c->tenant->id)->where('branch_id', $b->id)->exists())
                || DB::table('stock_balances')->where('tenant_id', $this->c->tenant->id)->where('branch_id', $b->id)->where('quantity', '!=', 0)->exists();
            if ($used) {
                Decimal::fail('branch', 'This branch has sales, shifts or stock history and cannot be deleted. Its records must stay for your reports.');
            }
            DB::table('branches')->where('id', $b->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
            Audit::record('branch.deleted', $this->c->tenant->id, $b->public_id, ['name' => $b->name]);

            return ['message' => 'Branch deleted.'];
        });
    }

    public function registers(string $branch)
    {
        $b = $this->readable($branch);
        $open = DB::table('register_shifts as s')->join('users as u', 'u.id', '=', 's.user_id')->where('s.tenant_id', $this->c->tenant->id)->where('s.branch_id', $b->id)->whereNull('s.closed_at')
            ->get(['s.register_id', 's.public_id', 's.opened_at', 'u.name'])->keyBy('register_id');
        $rows = DB::table('registers')->where('tenant_id', $this->c->tenant->id)->where('branch_id', $b->id)->orderBy('id')->get()
            ->map(fn ($x) => $this->presentRegister($x, $b->public_id, $open->get($x->id)));

        return ['branch' => $b->public_id, 'registers' => $rows, 'limit' => $this->limit('registers'), 'used' => $this->used('registers')];
    }

    private function presentRegister(object $x, string $branch, ?object $shift = null): array
    {
        return ['public_id' => $x->public_id, 'name' => $x->name, 'active' => (bool) $x->active, 'branch' => $branch,
            'open_shift' => $shift ? ['public_id' => $shift->public_id, 'cashier' => $shift->name, 'opened_at' => $shift->opened_at] : null];
    }

    public function createRegister(Request $r, string $branch)
    {
        $b = $this->scope->branch($branch, 'branches.manage');
        $data = $r->validate(['name' => 'required|string|max:100']);

        return DB::transaction(function () use ($b, $data) {
            DB::table('tenants')->where('id', $this->c->tenant->id)->lockForUpdate()->first();
            $this->assertUniqueName('registers', $b->id, $data['name']);
            $this->e->assertDefinedLimit($this->c->tenant->id, 'registers', $this->used('registers'));
            $uuid = (string) Str::uuid();
            DB::table('registers')->insert(['tenant_id' => $this->c->tenant->id, 'branch_id' => $b->id, 'public_id' => $uuid, 'name' => $data['name'], 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('register.created', $this->c->tenant->id, $uuid, ['branch' => $b->public_id, 'name' => $data['name']]);

            return response()->json($this->presentRegister(DB::table('registers')->where('public_id', $uuid)->first(), $b->public_id), 201);
        });
    }

    public function updateRegister(Request $r, string $register)
    {
        $data = $r->validate(['name' => 'required_without:active|string|max:100', 'active' => 'required_without:name|boolean']);
        $found = DB::table('registers as x')->join('branches as b', 'b.id', '=', 'x.branch_id')->where('x.tenant_id', $this->c->tenant->id)->where('x.public_id', $register)->whereNull('b.deleted_at')
            ->first(['x.id', 'x.branch_id', 'b.public_id as branch']);
        abort_unless($found, 404, 'Register not found.');
        $this->c->authorize('branches.manage', $found->branch_id);

        return DB::transaction(function () use ($data, $found) {
            DB::table('tenants')->where('id', $this->c->tenant->id)->lockForUpdate()->first();
            // Lock every register of the branch (fixed order): serializes against a shift being
            // opened on this register and against a concurrent deactivation of its siblings.
            $siblings = DB::table('registers')->where('tenant_id', $this->c->tenant->id)->where('branch_id', $found->branch_id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $x = $siblings[$found->id];
            $changes = [];
            if (array_key_exists('name', $data) && $data['name'] !== $x->name) {
                $this->assertUniqueName('registers', $x->branch_id, $data['name'], $x->id);
                $changes['name'] = $data['name'];
            }
            $active = array_key_exists('active', $data) ? filter_var($data['active'], FILTER_VALIDATE_BOOLEAN) : (bool) $x->active;
            if ($active !== (bool) $x->active) {
                if (! $active) {
                    if (DB::table('register_shifts')->where('tenant_id', $this->c->tenant->id)->where('register_id', $x->id)->whereNull('closed_at')->exists()) {
                        Decimal::fail('active', 'This register has an open shift. Close the shift before deactivating the register.');
                    }
                    if ($siblings->where('active', true)->where('id', '!=', $x->id)->isEmpty()) {
                        Decimal::fail('active', 'Keep at least one active register in this branch.');
                    }
                } else {
                    $this->e->assertDefinedLimit($this->c->tenant->id, 'registers', $this->used('registers'));
                }
                $changes['active'] = $active;
            }
            if ($changes) {
                DB::table('registers')->where('id', $x->id)->update($changes + ['updated_at' => now()]);
                $meta = [];
                foreach ($changes as $key => $value) {
                    $meta[$key] = ['from' => $key === 'active' ? (bool) $x->active : $x->$key, 'to' => $value];
                }
                Audit::record('register.updated', $this->c->tenant->id, $x->public_id, $meta);
            }

            return $this->presentRegister(DB::table('registers')->find($x->id), $found->branch);
        });
    }

    public function warehouses(string $branch)
    {
        $b = $this->readable($branch);
        $rows = DB::table('warehouses')->where('tenant_id', $this->c->tenant->id)->where('branch_id', $b->id)->orderBy('id')->get()
            ->map(fn ($w) => ['public_id' => $w->public_id, 'name' => $w->name, 'branch' => $b->public_id]);

        return ['branch' => $b->public_id, 'warehouses' => $rows, 'limit' => $this->limit('warehouses'), 'used' => $this->used('warehouses')];
    }

    public function createWarehouse(Request $r, string $branch)
    {
        $b = $this->scope->branch($branch, 'branches.manage');
        $data = $r->validate(['name' => 'required|string|max:150']);

        return DB::transaction(function () use ($b, $data) {
            DB::table('tenants')->where('id', $this->c->tenant->id)->lockForUpdate()->first();
            $this->assertUniqueName('warehouses', $b->id, $data['name']);
            $this->e->assertDefinedLimit($this->c->tenant->id, 'warehouses', $this->used('warehouses'));
            $uuid = (string) Str::uuid();
            DB::table('warehouses')->insert(['tenant_id' => $this->c->tenant->id, 'branch_id' => $b->id, 'public_id' => $uuid, 'name' => $data['name'], 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('warehouse.created', $this->c->tenant->id, $uuid, ['branch' => $b->public_id, 'name' => $data['name']]);

            return response()->json(['public_id' => $uuid, 'name' => $data['name'], 'branch' => $b->public_id], 201);
        });
    }

    public function updateWarehouse(Request $r, string $warehouse)
    {
        $data = $r->validate(['name' => 'required|string|max:150']);
        $w = DB::table('warehouses as w')->join('branches as b', 'b.id', '=', 'w.branch_id')->where('w.tenant_id', $this->c->tenant->id)->where('w.public_id', $warehouse)->whereNull('b.deleted_at')
            ->first(['w.id', 'w.public_id', 'w.name', 'w.branch_id', 'b.public_id as branch']);
        abort_unless($w, 404, 'Warehouse not found.');
        $this->c->authorize('branches.manage', $w->branch_id);
        if ($data['name'] !== $w->name) {
            $this->assertUniqueName('warehouses', $w->branch_id, $data['name'], $w->id);
            DB::table('warehouses')->where('id', $w->id)->update(['name' => $data['name'], 'updated_at' => now()]);
            Audit::record('warehouse.updated', $this->c->tenant->id, $w->public_id, ['name' => ['from' => $w->name, 'to' => $data['name']]]);
        }

        return ['public_id' => $w->public_id, 'name' => $data['name'], 'branch' => $w->branch];
    }
}
