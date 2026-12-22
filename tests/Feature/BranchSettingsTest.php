<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ReceiptSettings;
use App\Services\TenantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class BranchSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private $tenant;

    private string $branch;

    private int $branchId;

    private string $register;

    private string $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->owner = User::factory()->create(['name' => 'Owner Person']);
        $this->tenant = app(TenantService::class)->create($this->owner, 'Branch Store');
        $this->branch = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->branchId = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('id');
        $this->register = DB::table('registers')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->warehouse = DB::table('warehouses')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->actAs($this->owner);
    }

    private function actAs(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web')->withHeader('X-Tenant-ID', $this->tenant->public_id);
    }

    private function staff(array $permissions, ?int $branchId = null): User
    {
        $user = User::factory()->create();
        DB::table('tenant_users')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id]);
        $role = DB::table('roles')->insertGetId(['tenant_id' => $this->tenant->id, 'public_id' => (string) Str::uuid(), 'name' => 'Custom '.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);
        foreach (DB::table('permissions')->whereIn('key', $permissions)->pluck('id') as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        }
        DB::table('user_role_assignments')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'role_id' => $role, 'branch_id' => $branchId]);

        return $user;
    }

    private function plan(string $key, array $limits = []): void
    {
        $plan = DB::table('plans')->where('key', $key)->first();
        if ($limits) {
            DB::table('plans')->where('id', $plan->id)->update(['limits' => json_encode(array_replace(json_decode($plan->limits, true), $limits))]);
        }
        DB::table('subscriptions')->where('tenant_id', $this->tenant->id)->update(['plan_id' => $plan->id]);
    }

    private function openShift(string $register): TestResponse
    {
        return $this->postJson('/api/v1/operations/shifts', ['branch' => $this->branch, 'register' => $register, 'opening_float' => '500.00', 'idempotency_key' => (string) Str::uuid()]);
    }

    public function test_owner_edits_branch_and_phone_is_returned_everywhere(): void
    {
        $this->putJson("/api/v1/branches/$this->branch", ['name' => 'Saddar Branch', 'address' => 'Shop 4, Saddar', 'phone' => '0300-1112223'])->assertOk()
            ->assertJson(['public_id' => $this->branch, 'name' => 'Saddar Branch', 'address' => 'Shop 4, Saddar', 'phone' => '0300-1112223']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.updated', 'subject' => $this->branch]);
        $this->getJson('/api/v1/business')->assertOk()->assertJsonPath('branches.0.phone', '0300-1112223')->assertJsonPath('branches.0.address', 'Shop 4, Saddar');
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('branches.0.phone', '0300-1112223');

        // Omitted optional fields keep their values; an explicit null clears them.
        $this->putJson("/api/v1/branches/$this->branch", ['name' => 'Saddar'])->assertOk()->assertJsonPath('phone', '0300-1112223');
        $this->putJson("/api/v1/branches/$this->branch", ['name' => 'Saddar', 'phone' => null])->assertOk()->assertJsonPath('phone', null);
        $this->putJson("/api/v1/branches/$this->branch", ['name' => '', 'phone' => str_repeat('1', 31)])->assertUnprocessable()->assertJsonValidationErrors(['name', 'phone']);

        // Creating a branch accepts a phone too.
        $this->plan('standard');
        $this->postJson('/api/v1/branches', ['name' => 'Gulberg', 'phone' => '042-111'])->assertCreated()->assertJsonPath('phone', '042-111');
    }

    public function test_receipt_resolve_prefers_branch_phone_and_sales_keep_their_snapshot(): void
    {
        $this->putJson('/api/v1/settings/receipt', ['show_logo' => true, 'display_name' => null, 'address' => 'Business Road', 'phone' => '021-0000000', 'email' => null, 'show_tax_number' => true,
            'header_note' => null, 'policy' => null, 'footer_message' => null, 'show_customer' => true, 'default_paper' => '80', 'language' => 'en'])->assertOk();
        $this->assertSame('021-0000000', ReceiptSettings::resolve($this->tenant->fresh(), $this->branchId)['phone']);
        DB::table('branches')->where('id', $this->branchId)->update(['phone' => '  0321-5556667 ']);
        $header = ReceiptSettings::resolve($this->tenant->fresh(), $this->branchId);
        $this->assertSame('0321-5556667', $header['phone']);
        $this->assertSame('Business Road', $header['address']);
        // Without a branch (bootstrap's business-level header) the business phone stays.
        $this->assertSame('021-0000000', ReceiptSettings::resolve($this->tenant->fresh())['phone']);

        // A sale snapshots the branch phone; changing the branch phone later does not rewrite it.
        $p = $this->postJson('/api/v1/operations/products', ['name' => 'Cable', 'sku' => 'CBL1', 'type' => 'standard', 'unit' => 'piece', 'cost_price' => '50.0000', 'selling_price' => '100.00', 'tax_rate' => '0.0000', 'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true, 'barcodes' => []])->assertCreated()->json('public_id');
        $this->postJson('/api/v1/operations/inventory/adjustments', ['branch' => $this->branch, 'warehouse' => $this->warehouse, 'product' => $p, 'quantity' => '5.000', 'unit_cost' => '50.0000', 'type' => 'opening_stock', 'reason' => 'Initial', 'idempotency_key' => (string) Str::uuid()])->assertCreated();
        $shift = $this->openShift($this->register)->assertCreated()->json('public_id');
        $sale = $this->postJson('/api/v1/operations/sales', ['idempotency_key' => (string) Str::uuid(), 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'shift' => $shift, 'lines' => [['product' => $p, 'quantity' => '1.000', 'expected_unit_price' => '100.00']], 'payments' => [['method' => 'cash', 'amount' => '100.00']]])
            ->assertCreated()->assertJsonPath('receipt_header.phone', '0321-5556667')->json('public_id');
        $this->putJson("/api/v1/branches/$this->branch", ['name' => 'Main', 'phone' => '0999-9999999'])->assertOk();
        $this->getJson("/api/v1/operations/sales/$sale")->assertOk()->assertJsonPath('receipt_header.phone', '0321-5556667');
    }

    public function test_permissions_for_branch_register_and_warehouse_settings(): void
    {
        $cashier = $this->staff(['sales.create', 'products.view'], $this->branchId);
        $this->actAs($cashier);
        $this->putJson("/api/v1/branches/$this->branch", ['name' => 'Hacked'])->assertForbidden();
        $this->getJson("/api/v1/branches/$this->branch/registers")->assertForbidden();
        $this->postJson("/api/v1/branches/$this->branch/registers", ['name' => 'Till 2'])->assertForbidden();
        $this->putJson("/api/v1/registers/$this->register", ['active' => false])->assertForbidden();
        $this->postJson("/api/v1/branches/$this->branch/warehouses", ['name' => 'Back room'])->assertForbidden();
        $this->putJson("/api/v1/warehouses/$this->warehouse", ['name' => 'Renamed'])->assertForbidden();

        // branches.view reads but cannot write.
        $viewer = $this->staff(['branches.view'], $this->branchId);
        $this->actAs($viewer);
        $this->getJson("/api/v1/branches/$this->branch/registers")->assertOk()->assertJsonPath('registers.0.public_id', $this->register);
        $this->getJson("/api/v1/branches/$this->branch/warehouses")->assertOk()->assertJsonPath('warehouses.0.public_id', $this->warehouse);
        $this->postJson("/api/v1/branches/$this->branch/registers", ['name' => 'Till 2'])->assertForbidden();

        // A branch-scoped branches.manage grant manages that branch, but cannot delete branches.
        $manager = $this->staff(['branches.manage'], $this->branchId);
        $this->actAs($manager);
        $this->postJson("/api/v1/branches/$this->branch/registers", ['name' => 'Till 2'])->assertCreated();
        $this->deleteJson("/api/v1/branches/$this->branch")->assertForbidden();

        // Unverified members cannot write.
        $unverified = $this->staff(['branches.manage']);
        DB::table('users')->where('id', $unverified->id)->update(['email_verified_at' => null]);
        $this->actAs($unverified->fresh());
        $this->postJson("/api/v1/branches/$this->branch/warehouses", ['name' => 'Back room'])->assertForbidden();

        $this->assertDatabaseCount('warehouses', 1);
        $this->assertSame('Main stockroom', DB::table('warehouses')->value('name'));
    }

    public function test_registers_add_rename_and_deactivate_with_open_shift_guard(): void
    {
        $two = $this->postJson("/api/v1/branches/$this->branch/registers", ['name' => 'Till 2'])->assertCreated()
            ->assertJson(['name' => 'Till 2', 'active' => true, 'branch' => $this->branch, 'open_shift' => null])->json('public_id');
        $this->assertDatabaseHas('audit_logs', ['action' => 'register.created', 'subject' => $two]);
        $this->postJson("/api/v1/branches/$this->branch/registers", ['name' => 'till 2'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->putJson("/api/v1/registers/$two", [])->assertUnprocessable();
        $this->putJson("/api/v1/registers/$two", ['name' => 'Counter B'])->assertOk()->assertJsonPath('name', 'Counter B');

        // A register with an open shift cannot be deactivated.
        $this->openShift($two)->assertCreated();
        $this->getJson("/api/v1/branches/$this->branch/registers")->assertOk()->assertJsonPath('registers.1.open_shift.cashier', 'Owner Person')->assertJsonPath('used', 2)->assertJsonPath('limit', null);
        $this->putJson("/api/v1/registers/$two", ['active' => false])->assertUnprocessable()->assertJsonValidationErrors('active');
        $this->assertTrue((bool) DB::table('registers')->where('public_id', $two)->value('active'));

        // The first register has no shift: it can be deactivated (Counter B stays active).
        $this->putJson("/api/v1/registers/$this->register", ['active' => false])->assertOk()->assertJsonPath('active', false);
        $this->assertDatabaseHas('audit_logs', ['action' => 'register.updated', 'subject' => $this->register]);
        // Deactivated registers drop out of the POS bootstrap list.
        $this->assertSame([$two], collect($this->getJson('/api/v1/operations/bootstrap')->json('registers'))->pluck('public_id')->all());

        // Close the shift; the last active register still cannot be deactivated.
        $shift = DB::table('register_shifts')->whereNull('closed_at')->value('public_id');
        $this->postJson("/api/v1/operations/shifts/$shift/close", ['actual_cash' => '500.00', 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->putJson("/api/v1/registers/$two", ['active' => false])->assertUnprocessable()->assertJsonValidationErrors('active');

        // A deactivated register cannot open a new shift; reactivated it can.
        $this->openShift($this->register)->assertUnprocessable()->assertJsonValidationErrors('register');
        $this->putJson("/api/v1/registers/$this->register", ['active' => true])->assertOk()->assertJsonPath('active', true);
        $this->openShift($this->register)->assertCreated();
    }

    public function test_warehouses_add_and_rename_only(): void
    {
        $back = $this->postJson("/api/v1/branches/$this->branch/warehouses", ['name' => 'Back room'])->assertCreated()->assertJson(['name' => 'Back room', 'branch' => $this->branch])->json('public_id');
        $this->assertDatabaseHas('audit_logs', ['action' => 'warehouse.created', 'subject' => $back]);
        $this->postJson("/api/v1/branches/$this->branch/warehouses", ['name' => 'MAIN STOCKROOM'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->putJson("/api/v1/warehouses/$this->warehouse", ['name' => 'Shop floor'])->assertOk()->assertJsonPath('name', 'Shop floor');
        $this->assertDatabaseHas('audit_logs', ['action' => 'warehouse.updated', 'subject' => $this->warehouse]);
        $this->getJson("/api/v1/branches/$this->branch/warehouses")->assertOk()->assertJsonCount(2, 'warehouses')->assertJsonPath('warehouses.0.name', 'Shop floor')->assertJsonPath('limit', null);
        // There is no delete endpoint for warehouses.
        $this->deleteJson("/api/v1/warehouses/$this->warehouse")->assertStatus(405);
        $this->assertDatabaseCount('warehouses', 2);
    }

    public function test_register_and_warehouse_limits_apply_only_when_the_plan_defines_them(): void
    {
        // No registers/warehouses keys on the seeded plans: unlimited.
        foreach (range(2, 4) as $n) {
            $this->postJson("/api/v1/branches/$this->branch/registers", ['name' => "Till $n"])->assertCreated();
            $this->postJson("/api/v1/branches/$this->branch/warehouses", ['name' => "Room $n"])->assertCreated();
        }

        $this->plan('free', ['registers' => 4, 'warehouses' => 4]);
        $this->postJson("/api/v1/branches/$this->branch/registers", ['name' => 'Till 5'])->assertUnprocessable()->assertJsonValidationErrors('limit');
        $this->postJson("/api/v1/branches/$this->branch/warehouses", ['name' => 'Room 5'])->assertUnprocessable()->assertJsonValidationErrors('limit');
        $this->getJson("/api/v1/branches/$this->branch/registers")->assertOk()->assertJsonPath('limit', 4)->assertJsonPath('used', 4);

        // Deactivating frees a slot; reactivating past the limit is refused.
        $this->putJson("/api/v1/registers/$this->register", ['active' => false])->assertOk();
        $this->postJson("/api/v1/branches/$this->branch/registers", ['name' => 'Till 5'])->assertCreated();
        $this->putJson("/api/v1/registers/$this->register", ['active' => true])->assertUnprocessable()->assertJsonValidationErrors('limit');
        // Renaming is never limited.
        $this->putJson("/api/v1/registers/$this->register", ['name' => 'Old till'])->assertOk();
        $this->assertDatabaseCount('registers', 5);
        $this->assertDatabaseCount('warehouses', 4);
    }

    public function test_branch_delete_only_when_unused_and_never_the_last(): void
    {
        $this->deleteJson("/api/v1/branches/$this->branch")->assertUnprocessable()->assertJsonValidationErrors('branch');
        $this->plan('standard');
        $empty = $this->postJson('/api/v1/branches', ['name' => 'Empty'])->assertCreated()->json('public_id');
        $this->openShift($this->register)->assertCreated();
        // The main branch has shift history: kept.
        $this->deleteJson("/api/v1/branches/$this->branch")->assertUnprocessable()->assertJsonValidationErrors('branch');
        $this->deleteJson("/api/v1/branches/$empty")->assertOk();
        $this->assertNotNull(DB::table('branches')->where('public_id', $empty)->value('deleted_at'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'branch.deleted', 'subject' => $empty]);
        $this->getJson('/api/v1/business')->assertOk()->assertJsonCount(1, 'branches');
        $this->getJson("/api/v1/branches/$empty/registers")->assertNotFound();
        $this->putJson("/api/v1/branches/$empty", ['name' => 'Back'])->assertNotFound();
    }

    public function test_other_business_records_are_not_reachable(): void
    {
        $otherOwner = User::factory()->create();
        $other = app(TenantService::class)->create($otherOwner, 'Other Store');
        $branch = DB::table('branches')->where('tenant_id', $other->id)->value('public_id');
        $register = DB::table('registers')->where('tenant_id', $other->id)->value('public_id');
        $warehouse = DB::table('warehouses')->where('tenant_id', $other->id)->value('public_id');
        $this->putJson("/api/v1/branches/$branch", ['name' => 'Mine'])->assertNotFound();
        $this->getJson("/api/v1/branches/$branch/registers")->assertNotFound();
        $this->postJson("/api/v1/branches/$branch/warehouses", ['name' => 'Mine'])->assertNotFound();
        $this->putJson("/api/v1/registers/$register", ['active' => false])->assertNotFound();
        $this->putJson("/api/v1/warehouses/$warehouse", ['name' => 'Mine'])->assertNotFound();
        $this->deleteJson("/api/v1/branches/$branch")->assertNotFound();
    }
}
