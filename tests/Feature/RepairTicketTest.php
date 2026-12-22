<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RoleTemplates;
use App\Services\TenantService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class RepairTicketTest extends TestCase
{
    use RefreshDatabase;

    private const REPAIRS = '/api/v1/operations/repairs';

    private User $owner;

    private $tenant;

    private string $branch;

    private int $branchId;

    private string $warehouse;

    private string $register;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->owner = User::factory()->create(['name' => 'Owner Person']);
        $this->tenant = app(TenantService::class)->create($this->owner, 'Repair Shop');
        DB::table('tenants')->where('id', $this->tenant->id)->update(['timezone' => 'Asia/Karachi']);
        $this->tenant->refresh();
        $this->branch = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->branchId = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('id');
        $this->warehouse = DB::table('warehouses')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->register = DB::table('registers')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->actingAs($this->owner, 'web')->withHeader('X-Tenant-ID', $this->tenant->public_id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function body(array $extra = []): array
    {
        return array_replace(['idempotency_key' => (string) Str::uuid(), 'branch' => $this->branch, 'customer_name' => 'Walk In Ali', 'customer_phone' => '0300-1234567',
            'device_type' => 'Mobile', 'brand' => 'Samsung', 'model' => 'Galaxy A52', 'problem' => 'Screen broken, touch not working'], $extra);
    }

    private function ticket(array $extra = []): array
    {
        return $this->postJson(self::REPAIRS, $this->body($extra))->assertCreated()->json();
    }

    private function customer(string $phone = '03331112222', string $name = 'Bilal Khan'): string
    {
        return $this->postJson('/api/v1/operations/customers', ['branch' => $this->branch, 'name' => $name, 'phone' => $phone, 'price_tier' => 'retail', 'marketing_consent' => false, 'credit_limit' => '0.00'])->assertCreated()->json('public_id');
    }

    private function shift(?string $register = null, string $float = '1000.00'): string
    {
        return $this->postJson('/api/v1/operations/shifts', ['branch' => $this->branch, 'register' => $register ?? $this->register, 'opening_float' => $float, 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('public_id');
    }

    private function product(string $sku = 'LAB1'): string
    {
        $p = $this->postJson('/api/v1/operations/products', ['name' => 'Repair part '.$sku, 'sku' => $sku, 'type' => 'standard', 'unit' => 'piece', 'cost_price' => '60.0000', 'selling_price' => '100.00', 'tax_rate' => '0.0000', 'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true, 'barcodes' => []])->assertCreated()->json('public_id');
        $this->postJson('/api/v1/operations/inventory/adjustments', ['branch' => $this->branch, 'warehouse' => $this->warehouse, 'product' => $p, 'quantity' => '50.000', 'unit_cost' => '60.0000', 'type' => 'opening_stock', 'reason' => 'Initial count', 'idempotency_key' => (string) Str::uuid()])->assertCreated();

        return $p;
    }

    private function saleBody(string $product, string $shift, array $payments, array $extra = []): array
    {
        return array_replace(['idempotency_key' => (string) Str::uuid(), 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'shift' => $shift, 'lines' => [['product' => $product, 'quantity' => '2.000', 'expected_unit_price' => '100.00']], 'payments' => $payments], $extra);
    }

    private function setStatus(string $ticket, string $status, ?string $note = null)
    {
        return $this->postJson(self::REPAIRS."/$ticket/status", ['status' => $status] + ($note === null ? [] : ['note' => $note]));
    }

    private function deposit(string $ticket, array $body)
    {
        return $this->postJson(self::REPAIRS."/$ticket/deposits", array_replace(['idempotency_key' => (string) Str::uuid(), 'method' => 'cash', 'amount' => '500.00'], $body));
    }

    private function staff(array $permissions, ?int $branchId = null): User
    {
        $user = User::factory()->create(['name' => 'Staff '.Str::random(4)]);
        DB::table('tenant_users')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id]);
        $role = DB::table('roles')->insertGetId(['tenant_id' => $this->tenant->id, 'public_id' => (string) Str::uuid(), 'name' => 'Custom '.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);
        foreach (DB::table('permissions')->whereIn('key', $permissions)->pluck('id') as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        }
        DB::table('user_role_assignments')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'role_id' => $role, 'branch_id' => $branchId ?? $this->branchId]);

        return $user;
    }

    private function actAs(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web');
    }

    private function secondBranch(): array
    {
        $uuid = (string) Str::uuid();
        $id = DB::table('branches')->insertGetId(['public_id' => $uuid, 'tenant_id' => $this->tenant->id, 'name' => 'Saddar Branch', 'created_at' => now(), 'updated_at' => now()]);

        return [$uuid, $id];
    }

    private static function imei(string $base14): string
    {
        $sum = 0;
        for ($i = 0; $i < 14; $i++) {
            $d = (int) $base14[13 - $i];
            if ($i % 2 === 0) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
        }

        return $base14.((10 - $sum % 10) % 10);
    }

    public function test_feature_permission_roles_and_bootstrap(): void
    {
        $feature = DB::table('features')->where('key', 'repairs')->first();
        $this->assertSame(['pos', 'customers'], json_decode($feature->dependencies, true));
        $this->assertSame('Sales', $feature->category);
        foreach (['free', 'standard', 'premium'] as $plan) {
            $this->assertDatabaseHas('feature_entitlements', ['plan_id' => DB::table('plans')->where('key', $plan)->value('id'), 'feature_id' => $feature->id]);
        }
        $this->assertDatabaseHas('permissions', ['key' => 'repairs.manage', 'module' => 'repairs']);
        $boot = $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('modules.repairs', true);
        $this->assertContains('repairs.manage', $boot->json('branches.0.permissions'));
        $templates = RoleTemplates::all();
        foreach (['Business Admin', 'Branch Manager', 'Cashier', 'Sales Manager'] as $role) {
            $this->assertContains('repairs.manage', $templates[$role]);
        }
        $this->assertNotContains('repairs.manage', $templates['Inventory Manager']);
        $granted = DB::table('roles as r')->join('role_permissions as rp', 'rp.role_id', '=', 'r.id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('r.tenant_id', $this->tenant->id)->where('p.key', 'repairs.manage')->pluck('r.name')->all();
        $this->assertContains('Cashier', $granted);

        // The module can be switched off per business.
        DB::table('tenant_feature_overrides')->insert(['tenant_id' => $this->tenant->id, 'feature_id' => $feature->id, 'enabled' => false]);
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('modules.repairs', false);
        $this->getJson(self::REPAIRS.'?branch='.$this->branch)->assertForbidden();
        $this->postJson(self::REPAIRS, $this->body())->assertForbidden();
    }

    public function test_walk_in_and_customer_tickets_number_per_tenant(): void
    {
        $walkIn = $this->ticket();
        $this->assertSame('R-000001', $walkIn['number']);
        $this->assertSame('received', $walkIn['status']);
        $this->assertSame(['public_id' => null, 'name' => 'Walk In Ali', 'phone' => '0300-1234567', 'balance' => null], $walkIn['customer']);
        $this->assertSame(['type' => 'Mobile', 'brand' => 'Samsung', 'model' => 'Galaxy A52', 'serial' => null], $walkIn['device']);
        $this->assertSame(1, $walkIn['version']);
        $this->assertSame('created', $walkIn['events'][0]['type']);
        $this->assertSame('received', $walkIn['events'][0]['to_status']);
        $this->assertSame('Owner Person', $walkIn['events'][0]['user']['name']);
        $this->assertSame('Repair Shop', $walkIn['job_card']['display_name']);
        $this->assertSame('Device not collected within 30 days is not our responsibility.', $walkIn['job_card']['terms_text']);
        $this->assertSame([], $walkIn['deposits']);
        $this->assertSame('0.00', $walkIn['deposits_total']);

        // A khata customer: name and phone default from the customer.
        $customer = $this->customer();
        $linked = $this->ticket(['customer' => $customer, 'customer_name' => null, 'customer_phone' => null, 'estimate' => '1500', 'promised_at' => '2026-12-30',
            'serial' => ' sn-ab 12 ', 'accessories' => 'Charger, cover', 'condition_note' => 'Scratches on back', 'assigned_to' => $this->owner->public_id]);
        $this->assertSame('R-000002', $linked['number']);
        $this->assertSame(['public_id' => $customer, 'name' => 'Bilal Khan', 'phone' => '03331112222', 'balance' => '0.00'], $linked['customer']);
        $this->assertSame('1500.00', $linked['estimate']);
        $this->assertSame('2026-12-30', $linked['promised_at']);
        $this->assertSame('SN-AB 12', $linked['device']['serial']);
        $this->assertSame('Charger, cover', $linked['accessories']);
        $this->assertSame(['public_id' => $this->owner->public_id, 'name' => 'Owner Person'], $linked['assigned_to']);
        $this->assertSame(['created', 'assigned'], array_column($linked['events'], 'type'));
        $this->assertFalse($linked['warranty']['product_serial']);
        $this->getJson(self::REPAIRS.'/'.$linked['public_id'])->assertOk()->assertJsonPath('number', 'R-000002')->assertJsonPath('branch.public_id', $this->branch);

        // Numbers are per business.
        $other = User::factory()->create();
        $tenant2 = app(TenantService::class)->create($other, 'Other Shop');
        $branch2 = DB::table('branches')->where('tenant_id', $tenant2->id)->value('public_id');
        $this->actAs($other);
        $this->withHeader('X-Tenant-ID', $tenant2->public_id);
        $this->postJson(self::REPAIRS, $this->body(['branch' => $branch2]))->assertCreated()->assertJsonPath('number', 'R-000001');
        $this->actAs($this->owner);
        $this->withHeader('X-Tenant-ID', $this->tenant->public_id);
        $this->postJson(self::REPAIRS, $this->body())->assertCreated()->assertJsonPath('number', 'R-000003');
    }

    public function test_validation_rules(): void
    {
        $this->postJson(self::REPAIRS, $this->body(['customer_phone' => null]))->assertUnprocessable()->assertJsonValidationErrors('customer_phone');
        $this->postJson(self::REPAIRS, $this->body(['customer_name' => null]))->assertUnprocessable()->assertJsonValidationErrors('customer_name');
        $this->postJson(self::REPAIRS, $this->body(['customer_phone' => 'call me']))->assertUnprocessable()->assertJsonValidationErrors('customer_phone');
        $this->postJson(self::REPAIRS, $this->body(['problem' => 'ab']))->assertUnprocessable()->assertJsonValidationErrors('problem');
        $this->postJson(self::REPAIRS, $this->body(['problem' => str_repeat('x', 1001)]))->assertUnprocessable()->assertJsonValidationErrors('problem');
        $this->postJson(self::REPAIRS, $this->body(['device_type' => str_repeat('x', 41)]))->assertUnprocessable()->assertJsonValidationErrors('device_type');
        $this->postJson(self::REPAIRS, $this->body(['estimate' => '-5']))->assertUnprocessable()->assertJsonValidationErrors('estimate');
        $this->postJson(self::REPAIRS, $this->body(['passcode' => '1234']))->assertCreated()->assertJsonMissingPath('passcode');
        // A customer without a phone on file needs one typed.
        $customer = $this->postJson('/api/v1/operations/customers', ['branch' => $this->branch, 'name' => 'No Phone', 'price_tier' => 'retail', 'marketing_consent' => false, 'credit_limit' => '0.00'])->assertCreated()->json('public_id');
        $this->postJson(self::REPAIRS, $this->body(['customer' => $customer, 'customer_name' => null, 'customer_phone' => null]))->assertUnprocessable()->assertJsonValidationErrors('customer_phone');
        $this->postJson(self::REPAIRS, $this->body(['customer' => (string) Str::uuid()]))->assertUnprocessable()->assertJsonValidationErrors('customer');
        // Technician must be an active member with access to the branch.
        $this->postJson(self::REPAIRS, $this->body(['assigned_to' => User::factory()->create()->public_id]))->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        [, $otherBranch] = $this->secondBranch();
        $elsewhere = $this->staff(['repairs.manage'], $otherBranch);
        $this->postJson(self::REPAIRS, $this->body(['assigned_to' => $elsewhere->public_id]))->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
        $tech = $this->staff(['repairs.manage']);
        $this->postJson(self::REPAIRS, $this->body(['assigned_to' => $tech->public_id]))->assertCreated()->assertJsonPath('assigned_to.name', $tech->name);
        $this->assertDatabaseCount('repair_tickets', 2);
    }

    public function test_warranty_check_finds_sold_serial_and_ticket_snapshots_it(): void
    {
        $this->freeze('2026-12-22 06:00:00');
        $phone = $this->postJson('/api/v1/operations/products', ['name' => 'Galaxy A15', 'sku' => 'A15', 'type' => 'standard', 'unit' => 'piece', 'cost_price' => '40000.0000', 'selling_price' => '50000.00', 'tax_rate' => '0.0000',
            'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true, 'barcodes' => [], 'serial_tracking' => 'imei', 'warranty_months' => 12])->assertCreated()->json('public_id');
        $imei = self::imei('35693803564380');
        $this->postJson('/api/v1/operations/inventory/adjustments', ['branch' => $this->branch, 'warehouse' => $this->warehouse, 'product' => $phone, 'quantity' => '1', 'unit_cost' => '40000.0000', 'type' => 'opening_stock', 'reason' => 'Opening', 'idempotency_key' => (string) Str::uuid(), 'serials' => [$imei]])->assertCreated();
        $sale = $this->postJson('/api/v1/operations/sales', ['idempotency_key' => (string) Str::uuid(), 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'shift' => $this->shift(),
            'lines' => [['product' => $phone, 'quantity' => '1', 'serials' => [$imei]]], 'payments' => [['method' => 'cash', 'amount' => '50000.00']]])->assertCreated()->json();

        $check = $this->getJson(self::REPAIRS.'/warranty-check?serial='.$imei)->assertOk()->json();
        $this->assertTrue($check['found']);
        $this->assertSame('Galaxy A15', $check['product']['name']);
        $this->assertSame($sale['public_id'], $check['sale']['public_id']);
        $this->assertSame($sale['receipt_number'], $check['sale']['receipt_number']);
        $this->assertSame('2027-12-22', $check['warranty_ends_at']);
        $this->assertTrue($check['under_warranty']);
        $this->getJson(self::REPAIRS.'/warranty-check?serial=NOTSOLD1')->assertOk()->assertExactJson(['found' => false, 'product' => null, 'sale' => null, 'warranty_ends_at' => null, 'under_warranty' => false]);
        $this->getJson(self::REPAIRS.'/warranty-check')->assertUnprocessable()->assertJsonValidationErrors('serial');

        // Typed with spaces / dashes: still matches the IMEI and snapshots the warranty.
        $spaced = substr($imei, 0, 5).' '.substr($imei, 5, 5).'-'.substr($imei, 10);
        $ticket = $this->ticket(['serial' => $spaced]);
        $this->assertTrue($ticket['under_warranty']);
        $this->assertSame(['product_serial' => true, 'ends_at' => '2027-12-22', 'under_warranty' => true, 'sale' => ['public_id' => $sale['public_id'], 'receipt_number' => $sale['receipt_number']]], $ticket['warranty']);
        $this->assertNotNull(DB::table('repair_tickets')->where('public_id', $ticket['public_id'])->value('product_serial_id'));

        // After the warranty ended the snapshot says so; the earlier ticket keeps its snapshot.
        $this->freeze('2028-01-10 06:00:00');
        $late = $this->ticket(['serial' => $imei]);
        $this->assertFalse($late['under_warranty']);
        $this->assertSame('2027-12-22', $late['warranty']['ends_at']);
        $this->assertTrue($this->getJson(self::REPAIRS.'/'.$ticket['public_id'])->json('under_warranty'));
        $this->getJson(self::REPAIRS.'/warranty-check?serial='.$imei)->assertOk()->assertJsonPath('found', true)->assertJsonPath('under_warranty', false);
    }

    private function freeze(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($utc, 'UTC'));
    }

    public function test_status_transitions(): void
    {
        $t = $this->ticket()['public_id'];
        $this->setStatus($t, 'diagnosing')->assertOk()->assertJsonPath('status', 'diagnosing')->assertJsonPath('version', 2);
        $this->setStatus($t, 'diagnosing')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->setStatus($t, 'delivered', 'No charge, warranty')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->setStatus($t, 'waiting_parts')->assertOk();
        $this->setStatus($t, 'received')->assertOk();
        $this->setStatus($t, 'in_repair')->assertOk();
        $this->setStatus($t, 'ready')->assertOk();
        $this->setStatus($t, 'delivered')->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->setStatus($t, 'bogus')->assertUnprocessable()->assertJsonValidationErrors('status');
        $doc = $this->setStatus($t, 'delivered', 'Warranty repair, no charge')->assertOk()->assertJsonPath('status', 'delivered')->json();
        $this->assertNotNull($doc['delivered_at']);
        $this->assertNull($doc['sale']);
        $last = end($doc['events']);
        $this->assertSame(['status', 'ready', 'delivered', 'Warranty repair, no charge'], [$last['type'], $last['from_status'], $last['to_status'], $last['note']]);
        // Final.
        $this->setStatus($t, 'received')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->setStatus($t, 'cancelled', 'Changed mind')->assertUnprocessable()->assertJsonValidationErrors('status');

        $c = $this->ticket()['public_id'];
        $this->setStatus($c, 'cancelled')->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->setStatus($c, 'cancelled', 'ab')->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->setStatus($c, 'cancelled', 'Customer took it back')->assertOk()->assertJsonPath('status', 'cancelled');
        $this->setStatus($c, 'ready')->assertUnprocessable()->assertJsonValidationErrors('status');

        $u = $this->ticket()['public_id'];
        $this->setStatus($u, 'unrepairable')->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->setStatus($u, 'unrepairable', 'Board is dead')->assertOk()->assertJsonPath('status', 'unrepairable');
        $this->setStatus($u, 'in_repair')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->setStatus($u, 'delivered')->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->setStatus($u, 'delivered', 'Returned unrepaired')->assertOk()->assertJsonPath('status', 'delivered');
    }

    public function test_notes_and_events_are_append_only(): void
    {
        $t = $this->ticket()['public_id'];
        $doc = $this->postJson(self::REPAIRS."/$t/notes", ['note' => 'Ordered a new display from Hall Road'])->assertOk()->json();
        $this->assertSame(['type' => 'note', 'from_status' => null, 'to_status' => null, 'note' => 'Ordered a new display from Hall Road', 'user' => ['name' => 'Owner Person']], array_diff_key(end($doc['events']), ['created_at' => true]));
        $this->postJson(self::REPAIRS."/$t/notes", ['note' => ''])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson(self::REPAIRS."/$t/notes", ['note' => str_repeat('x', 1001)])->assertUnprocessable()->assertJsonValidationErrors('note');
        $id = DB::table('repair_ticket_events')->where('type', 'note')->value('id');
        try {
            DB::table('repair_ticket_events')->where('id', $id)->update(['note' => 'rewritten']);
            $this->fail('Events must be immutable.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }
        try {
            DB::table('repair_ticket_events')->where('id', $id)->delete();
            $this->fail('Events must not be deletable.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('cannot be deleted', $e->getMessage());
        }
        $this->assertSame(2, DB::table('repair_ticket_events')->count());
    }

    public function test_update_uses_optimistic_version(): void
    {
        $t = $this->ticket(['serial' => 'ABC123']);
        $tech = $this->staff(['repairs.manage']);
        $doc = $this->putJson(self::REPAIRS.'/'.$t['public_id'], ['version' => 1, 'model' => 'Galaxy A53', 'estimate' => '2500.5', 'assigned_to' => $tech->public_id])->assertOk()->json();
        $this->assertSame(2, $doc['version']);
        $this->assertSame('Galaxy A53', $doc['device']['model']);
        $this->assertSame('2500.50', $doc['estimate']);
        $this->assertSame('ABC123', $doc['device']['serial']);
        $this->assertSame($tech->name, $doc['assigned_to']['name']);
        $events = array_slice($doc['events'], -2);
        $this->assertSame(['updated', 'Changed: model, estimate'], [$events[0]['type'], $events[0]['note']]);
        $this->assertSame(['assigned', 'Assigned to '.$tech->name], [$events[1]['type'], $events[1]['note']]);

        // Stale version.
        $this->putJson(self::REPAIRS.'/'.$t['public_id'], ['version' => 1, 'brand' => 'Apple'])->assertStatus(409);
        $this->putJson(self::REPAIRS.'/'.$t['public_id'], ['brand' => 'Apple'])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->putJson(self::REPAIRS.'/'.$t['public_id'], ['version' => 2, 'brand' => null])->assertUnprocessable()->assertJsonValidationErrors('brand');
        // No change: no event, same version.
        $same = $this->putJson(self::REPAIRS.'/'.$t['public_id'], ['version' => 2, 'model' => 'Galaxy A53'])->assertOk()->json();
        $this->assertSame(2, $same['version']);
        $this->assertCount(count($doc['events']), $same['events']);
        $this->putJson(self::REPAIRS.'/'.$t['public_id'], ['version' => 2, 'assigned_to' => null])->assertOk()->assertJsonPath('assigned_to', null)->assertJsonPath('version', 3);

        // Closed tickets cannot be edited.
        $this->setStatus($t['public_id'], 'cancelled', 'Not needed')->assertOk()->assertJsonPath('version', 4);
        $this->putJson(self::REPAIRS.'/'.$t['public_id'], ['version' => 4, 'brand' => 'Apple'])->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_cash_deposit_enters_the_drawer_and_becomes_store_credit(): void
    {
        $customer = $this->customer();
        $t = $this->ticket(['customer' => $customer])['public_id'];
        $shift = $this->shift();
        $this->assertSame('1000.00', $this->getJson('/api/v1/operations/bootstrap')->json('shift.expected_cash'));

        $this->deposit($t, ['amount' => '500.00'])->assertUnprocessable()->assertJsonValidationErrors('shift');
        $this->deposit($t, ['method' => 'bank_transfer', 'amount' => '100.00'])->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->deposit($t, ['amount' => '0.00', 'shift' => $shift])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->deposit($t, ['method' => 'card', 'shift' => $shift])->assertUnprocessable()->assertJsonValidationErrors('method');
        $key = (string) Str::uuid();
        $doc = $this->deposit($t, ['idempotency_key' => $key, 'shift' => $shift])->assertCreated()->json();
        $this->assertSame('500.00', $doc['deposits_total']);
        $this->assertSame('-500.00', $doc['customer']['balance']);
        $this->assertCount(1, $doc['deposits']);
        $this->assertSame(['amount' => '500.00', 'method' => 'cash', 'reference' => null], array_intersect_key($doc['deposits'][0], ['amount' => 1, 'method' => 1, 'reference' => 1]));
        $this->assertSame('deposit', end($doc['events'])['type']);
        // Exact replay is acknowledged once; a different body under the key is a conflict.
        $this->deposit($t, ['idempotency_key' => $key, 'shift' => $shift])->assertCreated()->assertJsonPath('deposits_total', '500.00');
        $this->deposit($t, ['idempotency_key' => $key, 'shift' => $shift, 'amount' => '600.00'])->assertStatus(409);
        $this->assertSame(1, DB::table('customer_ledger')->where('type', 'deposit')->count());
        $row = DB::table('customer_ledger')->where('type', 'deposit')->first();
        $this->assertSame('-500.00', bcadd((string) $row->amount, '0', 2));
        $this->assertSame(DB::table('repair_tickets')->where('public_id', $t)->value('id'), (int) $row->repair_ticket_id);
        $this->assertSame('-500.00', bcadd((string) DB::table('customers')->where('public_id', $customer)->value('balance'), '0', 2));

        // Cash advances are expected in the drawer and counted as collections.
        $this->assertSame('1500.00', $this->getJson('/api/v1/operations/bootstrap')->json('shift.expected_cash'));
        $this->deposit($t, ['method' => 'wallet', 'amount' => '250.00', 'reference' => 'JC-998877'])->assertCreated()->assertJsonPath('deposits_total', '750.00')->assertJsonPath('customer.balance', '-750.00');
        $this->assertSame('1500.00', $this->getJson('/api/v1/operations/bootstrap')->json('shift.expected_cash'));
        $summary = $this->getJson('/api/v1/operations/reports/summary?branch='.$this->branch)->assertOk();
        $summary->assertJsonPath('credit_collections', '750.00')->assertJsonPath('credit_collections_cash', '500.00');
        // The statement links the advance to its ticket.
        $this->getJson("/api/v1/operations/customers/$customer/ledger")->assertOk()->assertJsonPath('entries.0.type', 'deposit')->assertJsonPath('entries.0.repair_ticket.number', 'R-000001');
        $this->getJson(self::REPAIRS.'?branch='.$this->branch)->assertOk()->assertJsonPath('data.0.deposits_total', '750.00');

        // Walk-in tickets take no advance; closed tickets neither.
        $walkIn = $this->ticket()['public_id'];
        $this->deposit($walkIn, ['shift' => $shift])->assertUnprocessable()->assertJsonValidationErrors('customer');
        $this->setStatus($t, 'cancelled', 'Customer cancelled')->assertOk();
        $this->deposit($t, ['shift' => $shift])->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_delivery_sale_paid_from_deposit_links_and_delivers_the_ticket(): void
    {
        $customer = $this->customer();
        $product = $this->product();
        $shift = $this->shift();
        $t = $this->ticket(['customer' => $customer])['public_id'];
        $this->deposit($t, ['amount' => '200.00', 'shift' => $shift])->assertCreated();

        // Not ready yet: the sale is refused and nothing is written.
        $early = $this->saleBody($product, $shift, [['method' => 'credit', 'amount' => '200.00']], ['customer' => $customer, 'repair_ticket' => $t]);
        $this->postJson('/api/v1/operations/sales', $early)->assertUnprocessable()->assertJsonValidationErrors('repair_ticket');
        $this->assertDatabaseCount('sales', 0);
        $this->setStatus($t, 'ready')->assertOk();

        $sale = $this->postJson('/api/v1/operations/sales', $this->saleBody($product, $shift, [['method' => 'credit', 'amount' => '200.00']], ['customer' => $customer, 'repair_ticket' => $t]))->assertCreated()->json();
        $this->assertSame(['public_id' => $t, 'number' => 'R-000001'], $sale['repair_ticket']);
        $this->assertSame('200.00', $sale['total']);
        $this->getJson('/api/v1/operations/sales/'.$sale['public_id'])->assertOk()->assertJsonPath('repair_ticket.number', 'R-000001');
        $doc = $this->getJson(self::REPAIRS."/$t")->assertOk()->json();
        $this->assertSame('delivered', $doc['status']);
        $this->assertNotNull($doc['delivered_at']);
        $this->assertSame(['public_id' => $sale['public_id'], 'receipt_number' => $sale['receipt_number'], 'total' => '200.00'], $doc['sale']);
        $this->assertSame(['sale', 'status'], array_column(array_slice($doc['events'], -2), 'type'));
        $this->assertSame('delivered', end($doc['events'])['to_status']);
        $this->assertSame('0.00', $doc['customer']['balance']);
        // Drawer: float + cash advance; the credit tender took no cash.
        $this->assertSame('1200.00', $this->getJson('/api/v1/operations/bootstrap')->json('shift.expected_cash'));

        // A second sale on the same ticket is refused and rolls back.
        $this->postJson('/api/v1/operations/sales', $this->saleBody($product, $shift, [['method' => 'cash', 'amount' => '200.00']], ['repair_ticket' => $t]))->assertUnprocessable()->assertJsonValidationErrors('repair_ticket');
        $this->assertDatabaseCount('sales', 1);
        // Exact retry of the delivered sale is still acknowledged.
        $this->postJson('/api/v1/operations/sales', $this->saleBody($product, $shift, [['method' => 'credit', 'amount' => '200.00']], ['customer' => $customer, 'repair_ticket' => $t, 'idempotency_key' => $sale['public_id']]))->assertCreated()->assertJsonPath('public_id', $sale['public_id']);
        $this->assertDatabaseCount('sales', 1);

        // An unrepairable device may be handed back through a (diagnosis-fee) sale too.
        $u = $this->ticket()['public_id'];
        $this->setStatus($u, 'unrepairable', 'Motherboard short')->assertOk();
        $this->postJson('/api/v1/operations/sales', $this->saleBody($product, $shift, [['method' => 'cash', 'amount' => '200.00']], ['repair_ticket' => $u]))->assertCreated()->assertJsonPath('repair_ticket.public_id', $u);
        $this->getJson(self::REPAIRS."/$u")->assertJsonPath('status', 'delivered');
        // Plain sales carry no ticket.
        $this->postJson('/api/v1/operations/sales', $this->saleBody($product, $shift, [['method' => 'cash', 'amount' => '200.00']]))->assertCreated()->assertJsonPath('repair_ticket', null);
        // Unknown ticket.
        $this->postJson('/api/v1/operations/sales', $this->saleBody($product, $shift, [['method' => 'cash', 'amount' => '200.00']], ['repair_ticket' => (string) Str::uuid()]))->assertUnprocessable()->assertJsonValidationErrors('repair_ticket');
    }

    public function test_offline_and_sync_reject_repair_ticket(): void
    {
        $product = $this->product();
        $shift = $this->shift();
        $t = $this->ticket()['public_id'];
        $this->setStatus($t, 'ready')->assertOk();
        $offline = $this->saleBody($product, $shift, [['method' => 'cash', 'amount' => '200.00']], ['repair_ticket' => $t, 'channel' => 'offline', 'device_identifier' => (string) Str::uuid(), 'local_sequence' => 1,
            'client_occurred_at' => now()->subMinute()->toIso8601String(), 'cashier' => $this->owner->public_id]);
        $this->postJson('/api/v1/operations/sync', ['records' => [$offline]])->assertOk()->assertJsonPath('results.0.status', 'attention')->assertJsonPath('results.0.code', 422)
            ->assertJsonPath('results.0.errors.repair_ticket.0', 'Repair tickets can only be delivered online.');
        $this->postJson('/api/v1/operations/sales', $offline)->assertUnprocessable()->assertJsonValidationErrors('repair_ticket');
        $this->assertDatabaseCount('sales', 0);
        $this->getJson(self::REPAIRS."/$t")->assertJsonPath('status', 'ready');
    }

    public function test_permissions_and_branch_scoping(): void
    {
        $t = $this->ticket()['public_id'];
        $cashierOnly = $this->staff(['sales.create', 'sales.view']);
        $this->actAs($cashierOnly);
        $this->getJson(self::REPAIRS.'?branch='.$this->branch)->assertForbidden();
        $this->getJson(self::REPAIRS."/$t")->assertForbidden();
        $this->postJson(self::REPAIRS, $this->body())->assertForbidden();
        $this->setStatus($t, 'diagnosing')->assertForbidden();
        $this->getJson(self::REPAIRS.'/warranty-check?serial=ABC123')->assertForbidden();
        // Delivering through a sale needs the permission too.
        $this->actAs($this->owner);
        $product = $this->product();
        $this->setStatus($t, 'ready')->assertOk();
        $register = (string) Str::uuid();
        DB::table('registers')->insert(['public_id' => $register, 'tenant_id' => $this->tenant->id, 'branch_id' => $this->branchId, 'name' => 'Counter 2', 'active' => true]);
        $this->actAs($cashierOnly);
        $shift = $this->shift($register, '0.00');
        $this->postJson('/api/v1/operations/sales', $this->saleBody($product, $shift, [['method' => 'cash', 'amount' => '200.00']], ['repair_ticket' => $t]))->assertForbidden();

        // Permission in another branch only: tickets here are not visible.
        [$otherUuid, $otherId] = $this->secondBranch();
        $elsewhere = $this->staff(['repairs.manage'], $otherId);
        $this->actAs($elsewhere);
        $this->getJson(self::REPAIRS."/$t")->assertNotFound();
        $this->setStatus($t, 'diagnosing')->assertNotFound();
        $this->postJson(self::REPAIRS."/$t/notes", ['note' => 'Peek'])->assertNotFound();
        $this->getJson(self::REPAIRS.'?branch='.$this->branch)->assertForbidden();
        $this->postJson(self::REPAIRS, $this->body())->assertForbidden();
        $this->getJson(self::REPAIRS.'?branch='.$otherUuid)->assertOk()->assertJsonPath('total', 0);
        $mine = $this->postJson(self::REPAIRS, $this->body(['branch' => $otherUuid]))->assertCreated()->json();
        $this->assertSame('R-000002', $mine['number']);

        // A branch member with the permission works in their branch.
        $tech = $this->staff(['repairs.manage']);
        $this->actAs($tech);
        $this->getJson(self::REPAIRS."/$t")->assertOk();
        $this->getJson(self::REPAIRS.'/'.$mine['public_id'])->assertNotFound();
        $this->getJson(self::REPAIRS.'/warranty-check?serial=ABC123')->assertOk()->assertJsonPath('found', false);
    }

    public function test_tenant_isolation(): void
    {
        $t = $this->ticket()['public_id'];
        $other = User::factory()->create();
        $tenant2 = app(TenantService::class)->create($other, 'Other Shop');
        $this->actAs($other);
        $this->withHeader('X-Tenant-ID', $tenant2->public_id);
        $this->getJson(self::REPAIRS."/$t")->assertNotFound();
        $this->setStatus($t, 'diagnosing')->assertNotFound();
        $this->putJson(self::REPAIRS."/$t", ['version' => 1, 'brand' => 'Nokia'])->assertNotFound();
        $this->getJson(self::REPAIRS.'?branch='.$this->branch)->assertNotFound();
        $this->postJson(self::REPAIRS, $this->body())->assertNotFound();
        // Not a member of the first business at all.
        $this->withHeader('X-Tenant-ID', $this->tenant->public_id);
        $this->getJson(self::REPAIRS."/$t")->assertForbidden();
        $this->assertSame('Samsung', DB::table('repair_tickets')->where('public_id', $t)->value('brand'));
    }

    public function test_create_idempotency_replay_and_conflict(): void
    {
        $body = $this->body();
        $first = $this->postJson(self::REPAIRS, $body)->assertCreated()->json();
        $again = $this->postJson(self::REPAIRS, $body)->assertOk()->assertJsonPath('replayed', true)->json();
        $this->assertSame($first['public_id'], $again['public_id']);
        $this->assertSame('R-000001', $again['number']);
        $this->postJson(self::REPAIRS, array_replace($body, ['problem' => 'Battery drains fast']))->assertStatus(409);
        $this->postJson(self::REPAIRS, ['idempotency_key' => 'nope'] + $body)->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->assertDatabaseCount('repair_tickets', 1);
        $this->assertSame(1, DB::table('repair_ticket_events')->count());
        // The key belongs to its creator.
        $tech = $this->staff(['repairs.manage']);
        $this->actAs($tech);
        $this->postJson(self::REPAIRS, $body)->assertStatus(409);
    }

    public function test_list_filters_search_and_counts(): void
    {
        $a = $this->ticket(['customer_name' => 'Ahmed Raza', 'customer_phone' => '0321-5550001', 'model' => 'Redmi Note 12', 'serial' => 'SN77001']);
        $b = $this->ticket(['customer_name' => 'Sara Malik', 'customer_phone' => '0345-6660002', 'device_type' => 'LED TV', 'brand' => 'Haier', 'model' => 'H32D', 'problem' => str_repeat('No display. ', 20)]);
        $c = $this->ticket(['customer_name' => 'Usman Tariq', 'customer_phone' => '0300-7770003', 'device_type' => 'Laptop', 'brand' => 'Dell', 'model' => 'Latitude 5490']);
        $this->setStatus($b['public_id'], 'ready')->assertOk();
        $this->setStatus($c['public_id'], 'cancelled', 'Customer refused estimate')->assertOk();

        $list = $this->getJson(self::REPAIRS.'?branch='.$this->branch)->assertOk()->json();
        $this->assertSame([$b['public_id'], $a['public_id']], array_column($list['data'], 'public_id'));
        $this->assertSame(['received' => 1, 'diagnosing' => 0, 'waiting_parts' => 0, 'in_repair' => 0, 'ready' => 1], $list['counts']);
        $this->assertSame(25, $list['per_page']);
        $row = $list['data'][0];
        $this->assertSame(['public_id', 'number', 'status', 'customer', 'device', 'problem', 'estimate', 'deposits_total', 'assigned_to', 'promised_at', 'under_warranty', 'created_at', 'updated_at'], array_keys($row));
        $this->assertSame('R-000002', $row['number']);
        $this->assertSame(['public_id' => null, 'name' => 'Sara Malik', 'phone' => '0345-6660002'], $row['customer']);
        $this->assertSame(['type' => 'LED TV', 'brand' => 'Haier', 'model' => 'H32D', 'serial' => null], $row['device']);
        $this->assertLessThanOrEqual(123, mb_strlen($row['problem']));

        $ids = fn (string $query) => array_column($this->getJson(self::REPAIRS.'?branch='.$this->branch.'&'.$query)->assertOk()->json('data'), 'public_id');
        $this->assertSame([$c['public_id'], $b['public_id'], $a['public_id']], $ids('status=all'));
        $this->assertSame([$c['public_id']], $ids('status=cancelled'));
        $this->assertSame([$b['public_id']], $ids('status=ready'));
        $this->assertSame([$b['public_id']], $ids('q=R-000002'));
        $this->assertSame([$b['public_id']], $ids('q=r2'));
        $this->assertSame([$c['public_id']], $ids('status=all&q=000003'));
        $this->assertSame([$a['public_id']], $ids('q=5550001'));
        $this->assertSame([$a['public_id']], $ids('q=sn77'));
        $this->assertSame([$b['public_id']], $ids('q=sara'));
        $this->assertSame([$a['public_id']], $ids('q=redmi'));
        $this->assertSame([], $ids('q=latitude'));
        $this->assertSame([$c['public_id']], $ids('status=all&q=latitude'));
        $this->getJson(self::REPAIRS.'?branch='.$this->branch.'&status=lost')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson(self::REPAIRS)->assertUnprocessable()->assertJsonValidationErrors('branch');
    }
}
