<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TenantService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExpiryTrackingTest extends TestCase
{
    use RefreshDatabase;

    private const LIST = '/api/v1/operations/expiry';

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
        $this->tenant = app(TenantService::class)->create($this->owner, 'Kiryana Store');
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

    private function freeze(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($utc, 'UTC'));
    }

    private function module(string $key, ?bool $enabled): void
    {
        $feature = DB::table('features')->where('key', $key)->value('id');
        DB::table('tenant_feature_overrides')->where('tenant_id', $this->tenant->id)->where('feature_id', $feature)->delete();
        if ($enabled !== null) {
            DB::table('tenant_feature_overrides')->insert(['tenant_id' => $this->tenant->id, 'feature_id' => $feature, 'enabled' => $enabled]);
        }
    }

    private function product(string $sku, string $type = 'standard', bool $track = true): string
    {
        return $this->postJson('/api/v1/operations/products', ['name' => 'Item '.$sku, 'sku' => $sku, 'type' => $type, 'unit' => $type === 'weighted' ? 'kg' : 'piece', 'cost_price' => '50.0000', 'selling_price' => '100.00', 'tax_rate' => '0.0000', 'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true, 'track_expiry' => $track, 'barcodes' => []])->assertCreated()->json('public_id');
    }

    private function adjust(string $product, string $quantity, ?string $expiry = null, array $extra = [])
    {
        $body = ['branch' => $this->branch, 'warehouse' => $this->warehouse, 'product' => $product, 'quantity' => $quantity, 'unit_cost' => '50.0000', 'type' => str_starts_with($quantity, '-') ? 'expiry' : 'adjustment', 'reason' => 'Stock in', 'idempotency_key' => (string) Str::uuid()];
        if (str_starts_with($quantity, '-')) {
            unset($body['unit_cost']);
        }
        if ($expiry !== null) {
            $body['expiry_date'] = $expiry;
        }

        return $this->postJson('/api/v1/operations/inventory/adjustments', array_replace($body, $extra));
    }

    private function manual(string $product, string $quantity, string $expiry, array $extra = [])
    {
        return $this->postJson('/api/v1/operations/expiry-lots', array_replace(['branch' => $this->branch, 'warehouse' => $this->warehouse, 'product' => $product, 'quantity' => $quantity, 'expiry_date' => $expiry, 'idempotency_key' => (string) Str::uuid()], $extra));
    }

    private function sell(string $product, string $quantity): void
    {
        $shift = DB::table('register_shifts')->where('tenant_id', $this->tenant->id)->whereNull('closed_at')->value('public_id')
            ?? $this->postJson('/api/v1/operations/shifts', ['branch' => $this->branch, 'register' => $this->register, 'opening_float' => '0.00', 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('public_id');
        $this->postJson('/api/v1/operations/sales', ['idempotency_key' => (string) Str::uuid(), 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'shift' => $shift, 'lines' => [['product' => $product, 'quantity' => $quantity, 'expected_unit_price' => '100.00']], 'cart_discount' => '0.00', 'payments' => [['method' => 'cash', 'amount' => bcmul($quantity, '100', 2)]]])->assertCreated();
    }

    private function rows(string $query = ''): array
    {
        return $this->getJson(self::LIST."?branch={$this->branch}&warehouse={$this->warehouse}".$query)->assertOk()->json('data');
    }

    private function staff(array $permissions): User
    {
        $user = User::factory()->create();
        DB::table('tenant_users')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id]);
        $role = DB::table('roles')->insertGetId(['tenant_id' => $this->tenant->id, 'public_id' => (string) Str::uuid(), 'name' => 'Custom '.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);
        foreach (DB::table('permissions')->whereIn('key', $permissions)->pluck('id') as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        }
        DB::table('user_role_assignments')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'role_id' => $role, 'branch_id' => $this->branchId]);

        return $user;
    }

    private function actAs(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web');
    }

    private function day(int $offset): string
    {
        return now($this->tenant->timezone ?: 'UTC')->startOfDay()->addDays($offset)->toDateString();
    }

    public function test_product_flag_is_saved_shown_and_in_the_catalog_download(): void
    {
        $milk = $this->product('MILK');
        $soap = $this->product('SOAP', 'standard', false);
        $this->getJson("/api/v1/operations/products/$milk")->assertOk()->assertJsonPath('track_expiry', true);
        $this->getJson("/api/v1/operations/products/$soap")->assertOk()->assertJsonPath('track_expiry', false);
        $index = collect($this->getJson("/api/v1/operations/products?branch={$this->branch}&warehouse={$this->warehouse}")->assertOk()->json('data'))->keyBy('public_id');
        $this->assertTrue($index[$milk]['track_expiry']);
        $this->assertFalse($index[$soap]['track_expiry']);
        $this->assertArrayHasKey('plu', $index[$milk]);
        // Omitting the flag keeps it; services never track expiry.
        $this->putJson("/api/v1/operations/products/$milk", ['name' => 'Milk 1L', 'sku' => 'MILK', 'type' => 'standard', 'unit' => 'piece', 'selling_price' => '100.00', 'tax_rate' => '0.0000', 'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true, 'barcodes' => [], 'version' => 1])->assertOk();
        $this->assertTrue((bool) DB::table('products')->where('public_id', $milk)->value('track_expiry'));
        $service = $this->postJson('/api/v1/operations/products', ['name' => 'Delivery', 'sku' => 'SRV', 'type' => 'service', 'unit' => 'job', 'cost_price' => '0', 'selling_price' => '50.00', 'tax_rate' => '0.0000', 'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true, 'track_expiry' => true, 'barcodes' => []])->assertCreated()->json('public_id');
        $this->assertFalse((bool) DB::table('products')->where('public_id', $service)->value('track_expiry'));
        $this->postJson('/api/v1/operations/products', ['name' => 'Bad', 'sku' => 'BAD', 'type' => 'standard', 'unit' => 'piece', 'cost_price' => '0', 'selling_price' => '50.00', 'tax_rate' => '0.0000', 'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true, 'track_expiry' => 'maybe', 'barcodes' => []])->assertUnprocessable()->assertJsonValidationErrors('track_expiry');
    }

    public function test_remaining_quantities_are_derived_first_expired_first_out(): void
    {
        $milk = $this->product('MILK');
        $this->adjust($milk, '5', null)->assertCreated();               // no expiry recorded
        $this->adjust($milk, '4', $this->day(5))->assertCreated();      // lot A, expires first
        $this->adjust($milk, '6', $this->day(40))->assertCreated();     // lot B
        // On-hand 15 covers both lots fully; the extra 5 has no expiry recorded.
        $rows = $this->rows();
        $this->assertCount(2, $rows);
        $this->assertSame([$this->day(5), $this->day(40)], array_column($rows, 'expiry_date'));
        $this->assertSame(['4.000', '6.000'], array_column($rows, 'remaining_quantity'));
        $this->sell($milk, '8');   // on-hand 7: lot B keeps 6, lot A keeps 1
        $this->assertSame(['1.000', '6.000'], array_column($this->rows(), 'remaining_quantity'));
        $this->sell($milk, '1');   // on-hand 6: lot A is finished
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame($this->day(40), $rows[0]['expiry_date']);
        $this->assertSame('6.000', $rows[0]['remaining_quantity']);
        $this->sell($milk, '2');   // on-hand 4: lot B keeps 4
        $this->assertSame(['4.000'], array_column($this->rows(), 'remaining_quantity'));
        // Write-off with the existing expiry adjustment type; on-hand 0 finishes everything.
        $this->adjust($milk, '-4.000')->assertCreated();
        $this->assertSame([], $this->rows());
        $this->assertSame(['expired' => 0, 'expiring' => 0, 'warning_days' => 30], $this->getJson(self::LIST."?branch={$this->branch}")->assertOk()->json('summary'));
    }

    public function test_statuses_follow_the_tenant_calendar_and_warning_window(): void
    {
        DB::table('tenants')->where('id', $this->tenant->id)->update(['timezone' => 'Asia/Karachi']);
        // 20:00 UTC on 10 Jan is already 11 Jan in Karachi.
        $this->freeze('2027-01-10 20:00:00');
        $milk = $this->product('MILK');
        $dahi = $this->product('DAHI');
        $rice = $this->product('RICE', 'weighted');
        $this->adjust($milk, '3', '2027-01-10')->assertCreated();   // yesterday in Karachi: expired
        $this->adjust($milk, '2', '2027-01-11')->assertCreated();   // today: expiring, 0 days left
        $this->adjust($dahi, '5', '2027-02-10')->assertCreated();   // 30 days: expiring
        $this->adjust($rice, '2.5', '2027-02-11')->assertCreated(); // 31 days: ok
        $rows = $this->rows();
        $this->assertSame(['2027-01-10', '2027-01-11', '2027-02-10', '2027-02-11'], array_column($rows, 'expiry_date'));
        $this->assertSame([-1, 0, 30, 31], array_column($rows, 'days_left'));
        $this->assertSame(['expired', 'expiring', 'expiring', 'ok'], array_column($rows, 'status'));
        $this->assertSame(['public_id' => $rice, 'name' => 'Item RICE', 'sku' => 'RICE', 'unit' => 'kg', 'type' => 'weighted'], $rows[3]['product']);
        $this->assertSame('2.500', $rows[3]['remaining_quantity']);
        // Owner sees value at the warehouse's average cost.
        $this->assertSame('150.00', $rows[0]['value']);
        $this->assertSame('125.00', $rows[3]['value']);
        $response = $this->getJson(self::LIST."?branch={$this->branch}&status=expiring")->assertOk();
        $this->assertSame(['expiring', 'expiring'], array_column($response->json('data'), 'status'));
        $response->assertJsonPath('summary', ['expired' => 1, 'expiring' => 2, 'warning_days' => 30])->assertJsonPath('total', 2)->assertJsonPath('per_page', 50)->assertJsonPath('current_page', 1);
        $this->assertSame(['expired'], array_column($this->rows('&status=expired'), 'status'));
        // A wider window moves the 31-day lot into "expiring".
        $this->putJson('/api/v1/settings/inventory', ['expiry_warning_days' => 31])->assertOk();
        $this->assertSame('expiring', $this->rows()[3]['status']);
        // Alerts: one entry per product (its earliest open lot), only when expired or expiring.
        $alerts = $this->getJson("/api/v1/operations/expiry/alerts?warehouse={$this->warehouse}")->assertOk()->json();
        $this->assertSame([
            ['product' => $milk, 'status' => 'expired', 'expiry_date' => '2027-01-10'],
            ['product' => $dahi, 'status' => 'expiring', 'expiry_date' => '2027-02-10'],
            ['product' => $rice, 'status' => 'expiring', 'expiry_date' => '2027-02-11'],
        ], $alerts);
        $this->putJson('/api/v1/settings/inventory', ['expiry_warning_days' => 1])->assertOk();
        $this->assertSame([['product' => $milk, 'status' => 'expired', 'expiry_date' => '2027-01-10']], $this->getJson("/api/v1/operations/expiry/alerts?warehouse={$this->warehouse}")->assertOk()->json());
        // Once the expired units are sold through, the product's earliest open lot is today's.
        $this->sell($milk, '3');
        $this->assertSame([['product' => $milk, 'status' => 'expiring', 'expiry_date' => '2027-01-11']], $this->getJson("/api/v1/operations/expiry/alerts?warehouse={$this->warehouse}")->assertOk()->json());
    }

    public function test_goods_receipt_lines_record_expiry_lots(): void
    {
        $this->module('suppliers', true);
        $this->module('purchases', true);
        $milk = $this->product('MILK');
        $soap = $this->product('SOAP', 'standard', false);
        $supplier = $this->postJson('/api/v1/operations/suppliers', ['name' => 'Haleeb Distributor', 'phone' => '03211234567'])->assertCreated()->json('public_id');
        $body = ['supplier' => $supplier, 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'idempotency_key' => (string) Str::uuid(), 'lines' => [
            ['product' => $milk, 'quantity' => '12', 'unit_cost' => '45.0000', 'expiry_date' => $this->day(7)],
            ['product' => $soap, 'quantity' => '3', 'unit_cost' => '20.0000'],
        ]];
        $doc = $this->postJson('/api/v1/operations/goods-receipts', $body)->assertCreated()->json();
        $this->assertSame($this->day(7), $doc['lines'][0]['expiry_date']);
        $this->assertNull($doc['lines'][1]['expiry_date']);
        $this->getJson('/api/v1/operations/goods-receipts/'.$doc['public_id'])->assertOk()->assertJsonPath('lines.0.expiry_date', $this->day(7));
        $lot = DB::table('stock_expiry_lots')->where('tenant_id', $this->tenant->id)->sole();
        $this->assertSame(['goods_receipt', $doc['public_id'], '12.000'], [$lot->source_type, $lot->source_id, bcadd((string) $lot->quantity, '0', 3)]);
        // The expiry date is part of the idempotent payload.
        $this->assertSame($doc, $this->postJson('/api/v1/operations/goods-receipts', $body)->assertCreated()->json());
        $changed = $body;
        $changed['lines'][0]['expiry_date'] = $this->day(8);
        $this->postJson('/api/v1/operations/goods-receipts', $changed)->assertConflict();
        $this->assertSame(1, DB::table('stock_expiry_lots')->count());
        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(['expiring', '12.000'], [$rows[0]['status'], $rows[0]['remaining_quantity']]);
        // Invalid dates are rejected before anything is written.
        foreach (['2027-02-30', '07/01/2027', CarbonImmutable::now()->subDays(4000)->toDateString()] as $bad) {
            $body['idempotency_key'] = (string) Str::uuid();
            $body['lines'][0]['expiry_date'] = $bad;
            $this->postJson('/api/v1/operations/goods-receipts', $body)->assertUnprocessable()->assertJsonValidationErrors('lines.0.expiry_date');
        }
        // A date in the recent past is allowed (stock received already expired).
        $body['idempotency_key'] = (string) Str::uuid();
        $body['lines'][0]['expiry_date'] = $this->day(-2);
        $this->postJson('/api/v1/operations/goods-receipts', $body)->assertCreated();
        $this->assertSame('expired', $this->rows()[0]['status']);
    }

    public function test_adjustments_with_expiry_and_idempotency(): void
    {
        $milk = $this->product('MILK');
        $key = (string) Str::uuid();
        $this->adjust($milk, '10', $this->day(3), ['idempotency_key' => $key, 'type' => 'opening_stock'])->assertCreated();
        $lot = DB::table('stock_expiry_lots')->sole();
        $this->assertSame(['adjustment', $key, $this->day(3)], [$lot->source_type, $lot->source_id, substr((string) $lot->expiry_date, 0, 10)]);
        $this->adjust($milk, '10', $this->day(3), ['idempotency_key' => $key, 'type' => 'opening_stock'])->assertOk()->assertJsonPath('replayed', true);
        $this->adjust($milk, '10', $this->day(4), ['idempotency_key' => $key, 'type' => 'opening_stock'])->assertConflict();
        $this->adjust($milk, '10', null, ['idempotency_key' => $key, 'type' => 'opening_stock'])->assertConflict();
        $this->assertSame(1, DB::table('stock_expiry_lots')->count());
        // Removing stock cannot carry an expiry date.
        $this->adjust($milk, '-1.000', $this->day(3))->assertUnprocessable()->assertJsonValidationErrors('expiry_date');
        $this->adjust($milk, '-1.000', $this->day(3), ['type' => 'adjustment'])->assertUnprocessable()->assertJsonValidationErrors('expiry_date');
        $this->adjust($milk, '2', 'tomorrow')->assertUnprocessable()->assertJsonValidationErrors('expiry_date');
        // Adding stock without a date still works as before.
        $this->adjust($milk, '2')->assertCreated();
        $this->assertSame(1, DB::table('stock_expiry_lots')->count());
    }

    public function test_manual_lots_for_stock_on_the_shelf_are_idempotent(): void
    {
        $milk = $this->product('MILK');
        $rice = $this->product('RICE', 'weighted');
        $this->adjust($milk, '10')->assertCreated();
        $key = (string) Str::uuid();
        $first = $this->manual($milk, '6', $this->day(2), ['idempotency_key' => $key, 'note' => ' Top shelf '])->assertCreated()->json();
        $this->assertSame(['product', 'branch', 'warehouse', 'expiry_date', 'quantity', 'source_type', 'note'], array_values(array_diff(array_keys($first), ['public_id', 'created_at'])));
        $this->assertSame([$milk, $this->branch, $this->warehouse, $this->day(2), '6.000', 'manual', 'Top shelf'], [$first['product']['public_id'], $first['branch'], $first['warehouse'], $first['expiry_date'], $first['quantity'], $first['source_type'], $first['note']]);
        // No stock movement.
        $this->assertSame(1, DB::table('inventory_movements')->where('tenant_id', $this->tenant->id)->count());
        $this->assertSame($first, $this->manual($milk, '6', $this->day(2), ['idempotency_key' => $key, 'note' => 'Top shelf'])->assertOk()->json());
        $this->manual($milk, '5', $this->day(2), ['idempotency_key' => $key, 'note' => 'Top shelf'])->assertConflict();
        $this->manual($milk, '6', $this->day(9), ['idempotency_key' => $key, 'note' => 'Top shelf'])->assertConflict();
        $this->assertSame(1, DB::table('stock_expiry_lots')->count());
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $this->tenant->id, 'action' => 'inventory.expiry_recorded', 'subject' => $first['public_id']]);
        $this->manual($milk, '1.5', $this->day(2))->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->manual($milk, '0', $this->day(2))->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->manual($milk, '-1', $this->day(2))->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->manual($rice, '1.250', $this->day(2))->assertCreated();
        $this->manual((string) Str::uuid(), '1', $this->day(2))->assertNotFound();
        $service = $this->postJson('/api/v1/operations/products', ['name' => 'Delivery', 'sku' => 'SRV', 'type' => 'service', 'unit' => 'job', 'cost_price' => '0', 'selling_price' => '50.00', 'tax_rate' => '0.0000', 'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true, 'barcodes' => []])->assertCreated()->json('public_id');
        $this->manual($service, '1', $this->day(2))->assertUnprocessable()->assertJsonValidationErrors('product');
        $this->manual($milk, '1', '')->assertUnprocessable()->assertJsonValidationErrors('expiry_date');
        // Lots beyond on-hand are capped by derivation: 10 on hand, 6 dated.
        $this->assertSame(['6.000'], array_column($this->rows('&status=all'), 'remaining_quantity'));
    }

    public function test_permissions_and_module_gate(): void
    {
        $milk = $this->product('MILK');
        $this->adjust($milk, '4', $this->day(1))->assertCreated();
        // Product viewers see the list without value; inventory viewers too.
        $this->actAs($this->staff(['products.view']));
        $this->assertNull($this->rows()[0]['value']);
        $this->manual($milk, '1', $this->day(2))->assertForbidden();
        $this->actAs($this->staff(['inventory.view', 'products.view_cost']));
        $this->assertSame('200.00', $this->rows()[0]['value']);
        $this->manual($milk, '1', $this->day(2))->assertForbidden();
        // Cashiers (sales only) get the alert feed but not the list.
        $this->actAs($this->staff(['sales.create']));
        $this->getJson(self::LIST."?branch={$this->branch}")->assertForbidden();
        $this->getJson("/api/v1/operations/expiry/alerts?warehouse={$this->warehouse}")->assertOk()->assertJsonPath('0.product', $milk)->assertJsonPath('0.status', 'expiring');
        $this->actAs($this->staff(['reports.view']));
        $this->getJson("/api/v1/operations/expiry/alerts?warehouse={$this->warehouse}")->assertForbidden();
        $this->actAs($this->staff(['inventory.view', 'inventory.adjust']));
        $this->manual($milk, '1', $this->day(2))->assertCreated();
        $this->getJson('/api/v1/settings/inventory')->assertForbidden();
        $this->putJson('/api/v1/settings/inventory', ['expiry_warning_days' => 10])->assertForbidden();
        // Another business's warehouse and branch are not reachable.
        $this->actAs($this->owner);
        $other = app(TenantService::class)->create(User::factory()->create(), 'Other Store');
        $this->getJson('/api/v1/operations/expiry/alerts?warehouse='.DB::table('warehouses')->where('tenant_id', $other->id)->value('public_id'))->assertNotFound();
        $this->getJson(self::LIST.'?branch='.DB::table('branches')->where('tenant_id', $other->id)->value('public_id'))->assertNotFound();
        $this->getJson(self::LIST.'?branch='.$this->branch.'&warehouse='.DB::table('warehouses')->where('tenant_id', $other->id)->value('public_id'))->assertNotFound();
        $this->getJson(self::LIST.'?branch='.$this->branch.'&status=soon')->assertUnprocessable();
        // Gated by the inventory module.
        $this->module('inventory', false);
        $this->getJson(self::LIST."?branch={$this->branch}")->assertForbidden();
        $this->getJson("/api/v1/operations/expiry/alerts?warehouse={$this->warehouse}")->assertForbidden();
        $this->manual($milk, '1', $this->day(2))->assertForbidden();
    }

    public function test_lots_are_append_only(): void
    {
        $milk = $this->product('MILK');
        $this->adjust($milk, '4', $this->day(1))->assertCreated();
        foreach ([fn () => DB::table('stock_expiry_lots')->update(['quantity' => '9.000']), fn () => DB::table('stock_expiry_lots')->delete()] as $write) {
            try {
                $write();
                $this->fail('Expiry lots must be immutable.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('Stock expiry lot', $e->getMessage());
            }
        }
        try {
            DB::table('stock_expiry_lots')->insert(['tenant_id' => $this->tenant->id, 'public_id' => (string) Str::uuid(), 'branch_id' => $this->branchId, 'warehouse_id' => DB::table('warehouses')->where('public_id', $this->warehouse)->value('id'),
                'product_id' => DB::table('products')->where('public_id', $milk)->value('id'), 'expiry_date' => $this->day(1), 'quantity' => '0.000', 'source_type' => 'manual', 'created_by' => $this->owner->id, 'created_at' => now()]);
            $this->fail('Zero quantity lots must be rejected.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('positive', $e->getMessage());
        }
        $this->assertSame('4.000', bcadd((string) DB::table('stock_expiry_lots')->value('quantity'), '0', 3));
    }

    public function test_inventory_settings_validation_and_bootstrap(): void
    {
        $this->getJson('/api/v1/settings/inventory')->assertOk()->assertExactJson(['inventory' => ['expiry_warning_days' => 30, 'updated_at' => null], 'source' => 'defaults']);
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('inventory_settings', ['expiry_warning_days' => 30]);
        foreach ([0, 366, 'abc', 1.5, null] as $bad) {
            $this->putJson('/api/v1/settings/inventory', ['expiry_warning_days' => $bad])->assertUnprocessable()->assertJsonValidationErrors('expiry_warning_days');
        }
        $this->putJson('/api/v1/settings/inventory', ['expiry_warning_days' => '45'])->assertOk()->assertJsonPath('inventory.expiry_warning_days', 45)->assertJsonPath('source', 'saved');
        $this->getJson('/api/v1/settings/inventory')->assertOk()->assertJsonPath('inventory.expiry_warning_days', 45)->assertJsonPath('source', 'saved');
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('inventory_settings.expiry_warning_days', 45);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $this->tenant->id, 'action' => 'settings.inventory_updated']);
        // Other settings are untouched.
        $this->putJson('/api/v1/settings/tax', ['name' => 'GST', 'default_rate' => '18', 'tax_inclusive' => false])->assertOk();
        $this->getJson('/api/v1/settings/inventory')->assertOk()->assertJsonPath('inventory.expiry_warning_days', 45);
    }
}
