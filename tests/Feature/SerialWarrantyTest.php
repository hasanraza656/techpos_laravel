<?php

namespace Tests\Feature;

use App\Domain\Operations\SerialNumbers;
use App\Models\User;
use App\Services\TenantService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SerialWarrantyTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCTS = '/api/v1/operations/products';

    private const ADJUST = '/api/v1/operations/inventory/adjustments';

    private const SALES = '/api/v1/operations/sales';

    private User $owner;

    private $tenant;

    private string $branch;

    private int $branchId;

    private string $warehouse;

    private int $warehouseId;

    private string $register;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->owner = User::factory()->create(['name' => 'Owner Person']);
        $this->tenant = app(TenantService::class)->create($this->owner, 'Mobile Shop');
        DB::table('tenants')->where('id', $this->tenant->id)->update(['timezone' => 'Asia/Karachi']);
        $this->tenant->refresh();
        $this->branch = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->branchId = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('id');
        $this->warehouse = DB::table('warehouses')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->warehouseId = DB::table('warehouses')->where('tenant_id', $this->tenant->id)->value('id');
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

    /** A valid IMEI: 14 digits plus their Luhn check digit. */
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

    private function module(string $key, ?bool $enabled): void
    {
        $feature = DB::table('features')->where('key', $key)->value('id');
        DB::table('tenant_feature_overrides')->where('tenant_id', $this->tenant->id)->where('feature_id', $feature)->delete();
        if ($enabled !== null) {
            DB::table('tenant_feature_overrides')->insert(['tenant_id' => $this->tenant->id, 'feature_id' => $feature, 'enabled' => $enabled]);
        }
    }

    private function standardPlan(): void
    {
        DB::table('subscriptions')->where('tenant_id', $this->tenant->id)->update(['plan_id' => DB::table('plans')->where('key', 'standard')->value('id')]);
    }

    private function productBody(string $sku, array $extra = []): array
    {
        return array_replace(['name' => 'Phone '.$sku, 'sku' => $sku, 'type' => 'standard', 'unit' => 'piece', 'cost_price' => '40000.0000', 'selling_price' => '50000.00', 'tax_rate' => '0.0000',
            'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true, 'barcodes' => []], $extra);
    }

    private function product(string $sku, string $tracking = 'imei', array $extra = []): string
    {
        return $this->postJson(self::PRODUCTS, $this->productBody($sku, ['serial_tracking' => $tracking] + $extra))->assertCreated()->json('public_id');
    }

    private function adjust(string $product, string $quantity, array $serials = [], array $extra = [])
    {
        $body = ['branch' => $this->branch, 'warehouse' => $this->warehouse, 'product' => $product, 'quantity' => $quantity, 'unit_cost' => '40000.0000',
            'type' => str_starts_with($quantity, '-') ? 'damage' : 'opening_stock', 'reason' => 'Stock check', 'idempotency_key' => (string) Str::uuid()];
        if (str_starts_with($quantity, '-')) {
            unset($body['unit_cost']);
        }
        if ($serials) {
            $body['serials'] = $serials;
        }

        return $this->postJson(self::ADJUST, array_replace($body, $extra));
    }

    private function shift(): string
    {
        return DB::table('register_shifts')->where('tenant_id', $this->tenant->id)->where('user_id', $this->owner->id)->whereNull('closed_at')->value('public_id')
            ?? $this->postJson('/api/v1/operations/shifts', ['branch' => $this->branch, 'register' => $this->register, 'opening_float' => '0.00', 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('public_id');
    }

    private function saleBody(array $lines, array $extra = []): array
    {
        $total = '0.00';
        foreach ($lines as $line) {
            $total = bcadd($total, bcmul($line['quantity'], $line['price'] ?? '50000.00', 2), 2);
        }

        return array_replace(['idempotency_key' => (string) Str::uuid(), 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'shift' => $this->shift(),
            'lines' => array_map(fn ($l) => array_diff_key($l, ['price' => true]), $lines), 'cart_discount' => '0.00', 'payments' => [['method' => 'cash', 'amount' => $total]]], $extra);
    }

    private function sell(array $lines, array $extra = [])
    {
        return $this->postJson(self::SALES, $this->saleBody($lines, $extra));
    }

    private function serial(string $serial): ?object
    {
        return DB::table('product_serials')->where('tenant_id', $this->tenant->id)->where('serial', $serial)->first();
    }

    private function balance(string $product, ?int $warehouse = null): string
    {
        $q = DB::table('stock_balances')->where('warehouse_id', $warehouse ?? $this->warehouseId)->where('product_id', DB::table('products')->where('public_id', $product)->value('id'))->value('quantity');

        return bcadd((string) ($q ?? '0'), '0', 3);
    }

    /** For every serialized product and warehouse: in_stock serials == stock balance. */
    private function assertInvariant(): void
    {
        $products = DB::table('products')->where('tenant_id', $this->tenant->id)->where('serial_tracking', '!=', 'none')->pluck('id');
        foreach ($products as $product) {
            foreach (DB::table('warehouses')->where('tenant_id', $this->tenant->id)->pluck('id') as $warehouse) {
                $stock = bcadd((string) (DB::table('stock_balances')->where('warehouse_id', $warehouse)->where('product_id', $product)->value('quantity') ?? '0'), '0', 0);
                $serials = DB::table('product_serials')->where('product_id', $product)->where('warehouse_id', $warehouse)->where('status', 'in_stock')->count();
                $this->assertSame((int) $stock, $serials, "Serial invariant broken for product $product in warehouse $warehouse.");
            }
        }
    }

    private function staff(array $permissions): User
    {
        $user = User::factory()->create(['name' => 'Staff '.Str::random(4)]);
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

    private function secondWarehouse(): array
    {
        $uuid = (string) Str::uuid();
        $id = DB::table('warehouses')->insertGetId(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branchId, 'public_id' => $uuid, 'name' => 'Back store', 'created_at' => now(), 'updated_at' => now()]);

        return [$uuid, $id];
    }

    public function test_imei_luhn_and_serial_format_validation(): void
    {
        $this->assertSame('490154203237518', self::imei('49015420323751'));
        $this->assertTrue(SerialNumbers::luhn('490154203237518'));
        $this->assertFalse(SerialNumbers::luhn('490154203237519'));
        $this->assertSame('490154203237518', SerialNumbers::normalize('imei', ' 49-015420-323751-8 '));
        $this->assertNull(SerialNumbers::normalize('imei', '490154203237519'));
        $this->assertNull(SerialNumbers::normalize('imei', '49015420323751'));
        $this->assertSame('SN-AB 12/X', SerialNumbers::normalize('serial', '  sn-ab   12/x '));
        $this->assertNull(SerialNumbers::normalize('serial', 'ab'));
        $this->assertNull(SerialNumbers::normalize('serial', 'BAD#SERIAL'));
        $this->assertNull(SerialNumbers::normalize('serial', str_repeat('A', 61)));

        $phone = $this->product('PH1');
        $this->adjust($phone, '1', ['490154203237519'])->assertUnprocessable()->assertJsonValidationErrors('serials');
        $this->adjust($phone, '1', ['12345'])->assertUnprocessable()->assertJsonValidationErrors('serials');
        $this->adjust($phone, '1', ['49-015420-323751-8'])->assertCreated();
        $this->assertSame('in_stock', $this->serial('490154203237518')->status);
        $laptop = $this->product('LAP1', 'serial');
        $this->adjust($laptop, '1', ['ab'])->assertUnprocessable()->assertJsonValidationErrors('serials');
        $this->adjust($laptop, '1', [' 5cd-123 xyz '])->assertCreated();
        $this->assertSame('in_stock', $this->serial('5CD-123 XYZ')->status);
        $this->assertInvariant();
    }

    public function test_product_fields_are_saved_shown_listed_and_kept_when_omitted(): void
    {
        $phone = $this->product('PH1', 'imei', ['warranty_months' => 12, 'warranty_note' => 'Company warranty']);
        $this->getJson(self::PRODUCTS.'/'.$phone)->assertOk()->assertJsonPath('serial_tracking', 'imei')->assertJsonPath('warranty_months', 12)->assertJsonPath('warranty_note', 'Company warranty');
        $row = collect($this->getJson(self::PRODUCTS."?branch={$this->branch}&warehouse={$this->warehouse}")->assertOk()->json('data'))->firstWhere('public_id', $phone);
        $this->assertSame(['imei', 12, 'Company warranty'], [$row['serial_tracking'], $row['warranty_months'], $row['warranty_note']]);
        // Omitted fields keep the stored values (older clients).
        $this->putJson(self::PRODUCTS.'/'.$phone, $this->productBody('PH1', ['version' => 1, 'name' => 'Phone renamed']))->assertOk();
        $this->getJson(self::PRODUCTS.'/'.$phone)->assertOk()->assertJsonPath('serial_tracking', 'imei')->assertJsonPath('warranty_months', 12)->assertJsonPath('warranty_note', 'Company warranty');
        // Clearing the warranty.
        $this->putJson(self::PRODUCTS.'/'.$phone, $this->productBody('PH1', ['version' => 2, 'warranty_months' => null, 'warranty_note' => '']))->assertOk();
        $this->getJson(self::PRODUCTS.'/'.$phone)->assertOk()->assertJsonPath('warranty_months', null)->assertJsonPath('warranty_note', null);
        // Validation: tracking only for whole-unit stock products; warranty 0-120 months.
        $this->postJson(self::PRODUCTS, $this->productBody('RICE', ['type' => 'weighted', 'unit' => 'kg', 'serial_tracking' => 'imei']))->assertUnprocessable()->assertJsonValidationErrors('serial_tracking');
        $this->postJson(self::PRODUCTS, $this->productBody('FIX', ['type' => 'service', 'serial_tracking' => 'serial']))->assertUnprocessable()->assertJsonValidationErrors('serial_tracking');
        $this->postJson(self::PRODUCTS, $this->productBody('X1', ['serial_tracking' => 'barcode']))->assertUnprocessable()->assertJsonValidationErrors('serial_tracking');
        $this->postJson(self::PRODUCTS, $this->productBody('X2', ['warranty_months' => 121]))->assertUnprocessable()->assertJsonValidationErrors('warranty_months');
        $this->postJson(self::PRODUCTS, $this->productBody('X3', ['warranty_note' => str_repeat('a', 121)]))->assertUnprocessable()->assertJsonValidationErrors('warranty_note');
        // Defaults for products saved without the new fields.
        $plain = $this->postJson(self::PRODUCTS, $this->productBody('PLAIN'))->assertCreated()->json('public_id');
        $this->getJson(self::PRODUCTS.'/'.$plain)->assertOk()->assertJsonPath('serial_tracking', 'none')->assertJsonPath('warranty_months', null);
        // Catalog download carries the columns.
        $this->standardPlan();
        $this->module('bulk_data', true);
        $csv = $this->get('/api/v1/operations/catalog/export')->assertOk()->streamedContent();
        $lines = array_map(fn ($l) => str_getcsv($l, ',', '"', ''), array_filter(explode("\n", trim($csv))));
        $header = array_shift($lines);
        $this->assertContains('serial_tracking', $header);
        $phoneRow = array_combine($header, collect($lines)->first(fn ($l) => in_array('PH1', $l, true)));
        $this->assertSame(['imei', ''], [$phoneRow['serial_tracking'], $phoneRow['warranty_months']]);
    }

    public function test_tracking_mode_change_is_blocked_while_the_product_has_stock(): void
    {
        $phone = $this->product('PH1');
        $this->adjust($phone, '1', [self::imei('35000000000001')])->assertCreated();
        $this->putJson(self::PRODUCTS.'/'.$phone, $this->productBody('PH1', ['version' => 1, 'serial_tracking' => 'none']))->assertUnprocessable()->assertJsonValidationErrors('serial_tracking');
        // Other edits are fine while it has stock.
        $this->putJson(self::PRODUCTS.'/'.$phone, $this->productBody('PH1', ['version' => 1, 'name' => 'Phone X', 'serial_tracking' => 'imei']))->assertOk();
        // A plain product with stock cannot start tracking serials either.
        $plain = $this->postJson(self::PRODUCTS, $this->productBody('PLAIN'))->assertCreated()->json('public_id');
        $this->adjust($plain, '2')->assertCreated();
        $this->putJson(self::PRODUCTS.'/'.$plain, $this->productBody('PLAIN', ['version' => 1, 'serial_tracking' => 'serial']))->assertUnprocessable()->assertJsonValidationErrors('serial_tracking');
        // Once the stock is gone the mode can change.
        $this->adjust($phone, '-1', [self::imei('35000000000001')])->assertCreated();
        $this->putJson(self::PRODUCTS.'/'.$phone, $this->productBody('PH1', ['version' => 2, 'serial_tracking' => 'serial']))->assertOk();
        $this->getJson(self::PRODUCTS.'/'.$phone)->assertOk()->assertJsonPath('serial_tracking', 'serial');
        $this->assertInvariant();
    }

    public function test_goods_receipt_receives_serials_idempotently(): void
    {
        $this->module('suppliers', true);
        $this->module('purchases', true);
        $phone = $this->product('PH1');
        $soap = $this->postJson(self::PRODUCTS, $this->productBody('SOAP'))->assertCreated()->json('public_id');
        $supplier = $this->postJson('/api/v1/operations/suppliers', ['name' => 'Mobile Distributor', 'phone' => '03211234567'])->assertCreated()->json('public_id');
        $a = self::imei('35000000000011');
        $b = self::imei('35000000000012');
        $body = ['supplier' => $supplier, 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'idempotency_key' => (string) Str::uuid(), 'lines' => [
            ['product' => $phone, 'quantity' => '2', 'unit_cost' => '40000.0000', 'serials' => [$a, $b]],
            ['product' => $soap, 'quantity' => '3', 'unit_cost' => '20.0000'],
        ]];
        // Count mismatch, duplicates and serials on a plain product are rejected before anything is written.
        $bad = $body;
        $bad['lines'][0]['serials'] = [$a];
        $this->postJson('/api/v1/operations/goods-receipts', $bad)->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $bad['lines'][0]['serials'] = [$a, $a];
        $this->postJson('/api/v1/operations/goods-receipts', $bad)->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $bad['lines'][0]['serials'] = [$a, $b];
        $bad['lines'][1]['serials'] = ['ABC123', 'ABC124', 'ABC125'];
        $this->postJson('/api/v1/operations/goods-receipts', $bad)->assertUnprocessable()->assertJsonValidationErrors('lines.1.serials');
        unset($bad['lines'][0]['serials']);
        $this->postJson('/api/v1/operations/goods-receipts', $bad)->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $this->assertSame(0, DB::table('goods_receipts')->count());

        $doc = $this->postJson('/api/v1/operations/goods-receipts', $body)->assertCreated()->json();
        $this->assertSame([$a, $b], $doc['lines'][0]['serials']);
        $this->assertSame([], $doc['lines'][1]['serials']);
        $this->getJson('/api/v1/operations/goods-receipts/'.$doc['public_id'])->assertOk()->assertJsonPath('lines.0.serials', [$a, $b]);
        $this->assertSame('2.000', $this->balance($phone));
        // Serials are part of the idempotent payload.
        $this->assertSame($doc, $this->postJson('/api/v1/operations/goods-receipts', $body)->assertCreated()->json());
        $changed = $body;
        $changed['lines'][0]['serials'] = [$b, self::imei('35000000000013')];
        $this->postJson('/api/v1/operations/goods-receipts', $changed)->assertConflict();
        $this->assertSame(2, DB::table('product_serials')->count());
        $event = DB::table('product_serial_events')->where('product_serial_id', $this->serial($a)->id)->sole();
        $this->assertSame(['received', 'goods_receipt', $doc['public_id']], [$event->type, $event->source_type, $event->source_id]);
        // A serial already in stock cannot be received again.
        $again = $body;
        $again['idempotency_key'] = (string) Str::uuid();
        $again['lines'] = [['product' => $phone, 'quantity' => '1', 'unit_cost' => '40000.0000', 'serials' => [$a]]];
        $this->postJson('/api/v1/operations/goods-receipts', $again)->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        // An IMEI is unique across products.
        $other = $this->product('PH2');
        $again['lines'] = [['product' => $other, 'quantity' => '1', 'unit_cost' => '40000.0000', 'serials' => [$b]]];
        $this->postJson('/api/v1/operations/goods-receipts', $again)->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $this->assertSame('2.000', $this->balance($phone));
        $this->assertInvariant();
    }

    public function test_adjustment_receives_and_writes_off_serials(): void
    {
        $phone = $this->product('PH1');
        $a = self::imei('35000000000021');
        $b = self::imei('35000000000022');
        $c = self::imei('35000000000023');
        $this->adjust($phone, '2', [$a])->assertUnprocessable()->assertJsonValidationErrors('serials');
        $this->adjust($phone, '2')->assertUnprocessable()->assertJsonValidationErrors('serials');
        $this->assertSame('0.000', $this->balance($phone));
        $key = (string) Str::uuid();
        $this->adjust($phone, '3', [$a, $b, $c], ['idempotency_key' => $key])->assertCreated();
        // Replays must name the same serials.
        $this->adjust($phone, '3', [$c, $b, $a], ['idempotency_key' => $key])->assertOk()->assertJsonPath('replayed', true);
        $this->adjust($phone, '3', [$a, $b, self::imei('35000000000024')], ['idempotency_key' => $key])->assertConflict();
        $this->assertSame('3.000', $this->balance($phone));
        $this->assertInvariant();
        // Duplicate: already in stock.
        $this->adjust($phone, '1', [$a])->assertUnprocessable()->assertJsonValidationErrors('serials');
        // Write-off must name in-stock serials of this warehouse.
        $this->adjust($phone, '-1')->assertUnprocessable()->assertJsonValidationErrors('serials');
        $this->adjust($phone, '-1', [self::imei('35000000000025')])->assertUnprocessable()->assertJsonValidationErrors('serials');
        $this->adjust($phone, '-1', [$a])->assertCreated();
        $this->assertSame('written_off', $this->serial($a)->status);
        $this->assertSame('2.000', $this->balance($phone));
        $this->assertInvariant();
        $this->adjust($phone, '-1', [$a])->assertUnprocessable()->assertJsonValidationErrors('serials');
        // A written-off unit may come back (e.g. repaired) and is in stock again.
        $this->adjust($phone, '1', [$a])->assertCreated();
        $this->assertSame('in_stock', $this->serial($a)->status);
        $this->assertSame(['received', 'written_off', 'received'], DB::table('product_serial_events')->where('product_serial_id', $this->serial($a)->id)->orderBy('id')->pluck('type')->all());
        // Plain products cannot carry serials.
        $plain = $this->postJson(self::PRODUCTS, $this->productBody('PLAIN'))->assertCreated()->json('public_id');
        $this->adjust($plain, '1', ['ABC123'])->assertUnprocessable()->assertJsonValidationErrors('serials');
        $this->adjust($plain, '1')->assertCreated();
        $this->assertInvariant();
    }

    public function test_sale_sells_named_serials_with_warranty_in_the_tenant_timezone(): void
    {
        // 20:00 UTC on 31 Dec is already 1 Jan 2027 in Karachi: the warranty starts on the business date.
        $this->freeze('2026-12-31 20:00:00');
        $phone = $this->product('PH1', 'imei', ['warranty_months' => 12, 'warranty_note' => 'Company warranty']);
        $charger = $this->postJson(self::PRODUCTS, $this->productBody('CHG', ['selling_price' => '1000.00', 'warranty_months' => 6, 'warranty_note' => 'Shop warranty']))->assertCreated()->json('public_id');
        $cable = $this->postJson(self::PRODUCTS, $this->productBody('CBL', ['selling_price' => '500.00']))->assertCreated()->json('public_id');
        $this->adjust($charger, '5')->assertCreated();
        $this->adjust($cable, '5')->assertCreated();
        $a = self::imei('35000000000031');
        $b = self::imei('35000000000032');
        $c = self::imei('35000000000033');
        $this->adjust($phone, '3', [$a, $b, $c])->assertCreated();
        [$backUuid, $backId] = $this->secondWarehouse();
        $d = self::imei('35000000000034');
        $this->adjust($phone, '1', [$d], ['warehouse' => $backUuid])->assertCreated();
        $customer = $this->postJson('/api/v1/operations/customers', ['branch' => $this->branch, 'name' => 'Ali Khan', 'phone' => '03001234567', 'price_tier' => 'retail', 'marketing_consent' => false, 'credit_limit' => '0.00'])->assertCreated()->json('public_id');

        // Without serials, with too few, with a serial from another warehouse, or serials on a plain line: rejected.
        $this->sell([['product' => $phone, 'quantity' => '1']])->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $this->sell([['product' => $phone, 'quantity' => '2', 'serials' => [$a]]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $this->sell([['product' => $phone, 'quantity' => '1', 'serials' => [$d]]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $this->sell([['product' => $phone, 'quantity' => '1', 'serials' => [self::imei('35000000000039')]]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $this->sell([['product' => $cable, 'quantity' => '1', 'serials' => ['ABC123'], 'price' => '500.00']])->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertSame('3.000', $this->balance($phone));

        $body = $this->saleBody([
            ['product' => $cable, 'quantity' => '1', 'price' => '500.00'],
            ['product' => $phone, 'quantity' => '2', 'serials' => [$b, $a]],
            ['product' => $charger, 'quantity' => '1', 'price' => '1000.00'],
        ], ['customer' => $customer]);
        $sale = $this->postJson(self::SALES, $body)->assertCreated()->json();
        $line = $sale['lines'][1];
        $this->assertSame([$b, $a], $line['serials']);
        $this->assertSame([12, 'Company warranty', '2028-01-01'], [$line['warranty_months'], $line['warranty_note'], $line['warranty_ends_at']]);
        $this->assertSame([6, 'Shop warranty', '2027-07-01'], [$sale['lines'][2]['warranty_months'], $sale['lines'][2]['warranty_note'], $sale['lines'][2]['warranty_ends_at']]);
        $this->assertSame([null, null, null, []], [$sale['lines'][0]['warranty_months'], $sale['lines'][0]['warranty_note'], $sale['lines'][0]['warranty_ends_at'], $sale['lines'][0]['serials']]);
        $serial = $this->serial($a);
        $this->assertSame(['sold', '2028-01-01'], [$serial->status, substr((string) $serial->warranty_ends_at, 0, 10)]);
        $this->assertSame(DB::table('sales')->where('public_id', $sale['public_id'])->value('id'), (int) $serial->sale_id);
        $this->assertSame(DB::table('customers')->where('public_id', $customer)->value('id'), (int) $serial->customer_id);
        $this->assertSame((int) DB::table('sale_lines')->where('sale_id', $serial->sale_id)->where('position', 2)->value('id'), (int) $serial->sale_line_id);
        $this->assertSame('1.000', $this->balance($phone));
        $this->assertSame('in_stock', $this->serial($c)->status);
        $this->assertInvariant();
        // Idempotent replay returns the same document; reprint shows the serials too.
        $this->assertSame($sale['public_id'], $this->postJson(self::SALES, $body)->assertCreated()->json('public_id'));
        $this->getJson(self::SALES.'/'.$sale['public_id'])->assertOk()->assertJsonPath('lines.1.serials', [$b, $a])->assertJsonPath('lines.1.warranty_ends_at', '2028-01-01');
        // A sold serial cannot be sold again or received again.
        $this->sell([['product' => $phone, 'quantity' => '1', 'serials' => [$a]]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $this->adjust($phone, '1', [$a])->assertUnprocessable()->assertJsonPath('errors.serials.0', $a.' was already sold to a customer; use a sale return.');
        // The other warehouse's unit sells from there.
        $this->sell([['product' => $phone, 'quantity' => '1', 'serials' => [$d]]], ['warehouse' => $backUuid])->assertCreated();
        $this->assertSame('0.000', $this->balance($phone, $backId));
        $this->assertInvariant();
    }

    public function test_offline_sales_of_serialized_products_are_rejected(): void
    {
        $phone = $this->product('PH1');
        $cable = $this->postJson(self::PRODUCTS, $this->productBody('CBL', ['selling_price' => '500.00']))->assertCreated()->json('public_id');
        $this->adjust($cable, '5')->assertCreated();
        $a = self::imei('35000000000041');
        $this->adjust($phone, '1', [$a])->assertCreated();
        $device = (string) Str::uuid();
        $this->postJson('/api/v1/devices', ['device_identifier' => $device, 'name' => 'Offline counter', 'schema_version' => 1])->assertOk();
        $offline = fn (int $seq, array $lines) => $this->saleBody($lines, ['channel' => 'offline', 'device_identifier' => $device, 'cashier' => $this->owner->public_id, 'local_sequence' => $seq, 'payload_version' => 1, 'client_occurred_at' => now()->toIso8601String()]);
        $results = $this->postJson('/api/v1/operations/sync', ['records' => [
            $offline(1, [['product' => $phone, 'quantity' => '1', 'serials' => [$a]]]),
            $offline(2, [['product' => $cable, 'quantity' => '1', 'price' => '500.00']]),
        ]])->assertOk()->json('results');
        $this->assertSame(['attention', 422, "Serial-numbered items can't be sold offline."], [$results[0]['status'], $results[0]['code'], $results[0]['message']]);
        $this->assertSame('accepted', $results[1]['status']);
        $this->assertSame('in_stock', $this->serial($a)->status);
        $this->assertSame('1.000', $this->balance($phone));
        $this->assertSame(1, DB::table('sales')->count());
        $this->assertInvariant();
    }

    public function test_return_restocks_the_named_serials(): void
    {
        $this->standardPlan();
        $this->module('returns', true);
        $phone = $this->product('PH1', 'imei', ['warranty_months' => 12]);
        $a = self::imei('35000000000051');
        $b = self::imei('35000000000052');
        $c = self::imei('35000000000053');
        $this->adjust($phone, '3', [$a, $b, $c])->assertCreated();
        $sale = $this->sell([['product' => $phone, 'quantity' => '2', 'serials' => [$a, $b]]])->assertCreated()->json();
        $return = fn (array $line, ?string $key = null) => $this->postJson(self::SALES.'/'.$sale['public_id'].'/returns', ['idempotency_key' => $key ?? (string) Str::uuid(), 'shift' => $this->shift(), 'reason' => 'Customer changed mind', 'lines' => [$line]]);
        // Must name exactly the returned units, sold on this line.
        $return(['product' => $phone, 'quantity' => '1', 'restock' => true])->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $return(['product' => $phone, 'quantity' => '1', 'restock' => true, 'serials' => [$a, $b]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $return(['product' => $phone, 'quantity' => '1', 'restock' => true, 'serials' => [$c]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $this->assertSame(0, DB::table('sale_returns')->count());

        $key = (string) Str::uuid();
        $doc = $return(['product' => $phone, 'quantity' => '1', 'restock' => true, 'serials' => [$a]], $key)->assertCreated()->json();
        $this->assertSame([$a], $doc['lines'][0]['serials']);
        $this->getJson('/api/v1/operations/returns/'.$doc['public_id'])->assertOk()->assertJsonPath('lines.0.serials', [$a]);
        $serial = $this->serial($a);
        $this->assertSame(['in_stock', $this->warehouseId, null, null], [$serial->status, (int) $serial->warehouse_id, $serial->sale_id, $serial->warranty_ends_at]);
        $this->assertSame(['received', 'sold', 'returned'], DB::table('product_serial_events')->where('product_serial_id', $serial->id)->orderBy('id')->pluck('type')->all());
        $this->assertSame('2.000', $this->balance($phone));
        $this->assertInvariant();
        // Idempotent replay; the same serial cannot come back twice.
        $return(['product' => $phone, 'quantity' => '1', 'restock' => true, 'serials' => [$a]], $key)->assertCreated();
        $return(['product' => $phone, 'quantity' => '1', 'restock' => true, 'serials' => [$a]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        // The original receipt still lists both serials; the returned one is flagged.
        $this->getJson(self::SALES.'/'.$sale['public_id'])->assertOk()->assertJsonPath('lines.0.serials', [$a, $b])->assertJsonPath('lines.0.returned_serials', [$a])->assertJsonPath('lines.0.returned_quantity', '1.000');
        // The restocked unit sells again.
        $this->sell([['product' => $phone, 'quantity' => '1', 'serials' => [$a]]])->assertCreated();
        $this->assertSame('sold', $this->serial($a)->status);
        // Returned without restocking: the unit is written off, stock unchanged.
        $return(['product' => $phone, 'quantity' => '1', 'restock' => false, 'serials' => [$b]])->assertCreated();
        $this->assertSame('written_off', $this->serial($b)->status);
        $this->assertSame(['received', 'sold', 'returned', 'written_off'], DB::table('product_serial_events')->where('product_serial_id', $this->serial($b)->id)->orderBy('id')->pluck('type')->all());
        $this->assertSame('1.000', $this->balance($phone));
        $this->assertInvariant();
    }

    public function test_lookup_finds_units_by_full_and_partial_serial(): void
    {
        $this->freeze('2027-03-10 06:00:00');
        $phone = $this->product('PH1', 'imei', ['warranty_months' => 12, 'warranty_note' => 'Company warranty']);
        $a = self::imei('35111111111111');
        $b = self::imei('35222222222222');
        $this->adjust($phone, '2', [$a, $b])->assertCreated();
        $customer = $this->postJson('/api/v1/operations/customers', ['branch' => $this->branch, 'name' => 'Sara Ahmed', 'phone' => '03007654321', 'price_tier' => 'retail', 'marketing_consent' => false, 'credit_limit' => '0.00'])->assertCreated()->json('public_id');
        $sale = $this->sell([['product' => $phone, 'quantity' => '1', 'serials' => [$a]]], ['customer' => $customer])->assertCreated()->json();

        $this->getJson('/api/v1/operations/serials/lookup?q=1234')->assertUnprocessable()->assertJsonValidationErrors('q');
        $hit = $this->getJson('/api/v1/operations/serials/lookup?q='.$a)->assertOk()->json('data');
        $this->assertCount(1, $hit);
        $hit = $hit[0];
        $this->assertSame([$a, 'sold', null], [$hit['serial'], $hit['status'], $hit['warehouse']]);
        $this->assertSame(['public_id' => $phone, 'name' => 'Phone PH1', 'sku' => 'PH1', 'serial_tracking' => 'imei'], $hit['product']);
        $this->assertSame([$sale['public_id'], $sale['receipt_number'], 'Sara Ahmed', 'Owner Person'], [$hit['sale']['public_id'], $hit['sale']['receipt_number'], $hit['sale']['customer'], $hit['sale']['cashier']]);
        $this->assertSame(['months' => 12, 'note' => 'Company warranty', 'ends_at' => '2028-03-10', 'status' => 'active', 'days_left' => 366], $hit['warranty']);
        $this->assertSame(['received', 'sold'], array_column($hit['events'], 'type'));
        $this->assertSame([$sale['receipt_number'], 'sale', 'Owner Person'], [$hit['events'][1]['reference'], $hit['events'][1]['source_type'], $hit['events'][1]['user']]);
        // Last digits find it too; the unsold unit shows where it is.
        $this->assertSame([$a], array_column($this->getJson('/api/v1/operations/serials/lookup?q='.substr($a, -6))->assertOk()->json('data'), 'serial'));
        $other = $this->getJson('/api/v1/operations/serials/lookup?q='.substr($b, -5))->assertOk()->json('data.0');
        $this->assertSame(['in_stock', 'Main stockroom', null], [$other['status'], $other['warehouse'], $other['sale']]);
        $this->assertSame(['months' => 12, 'note' => 'Company warranty', 'ends_at' => null, 'status' => 'none', 'days_left' => null], $other['warranty']);
        $this->assertSame([], $this->getJson('/api/v1/operations/serials/lookup?q=99999')->assertOk()->json('data'));
        // After the end date the warranty is expired.
        $this->freeze('2028-03-11 06:00:00');
        $this->assertSame(['expired', -1], [$this->getJson('/api/v1/operations/serials/lookup?q='.$a)->json('data.0.warranty.status'), $this->getJson('/api/v1/operations/serials/lookup?q='.$a)->json('data.0.warranty.days_left')]);
        // Sales list search matches the IMEI.
        $this->freeze('2027-03-10 06:00:00');
        $found = $this->getJson("/api/v1/operations/sales?branch={$this->branch}&q=".substr($a, -7))->assertOk()->json('data');
        $this->assertSame([$sale['public_id']], array_column($found, 'public_id'));
        $this->assertSame([], $this->getJson("/api/v1/operations/sales?branch={$this->branch}&q=".substr($b, -7))->assertOk()->json('data'));
        // Permissions: sales.view or inventory.view.
        $this->actAs($this->staff(['sales.view']));
        $this->getJson('/api/v1/operations/serials/lookup?q='.$a)->assertOk()->assertJsonCount(1, 'data');
        $this->actAs($this->staff(['inventory.view']));
        $this->getJson('/api/v1/operations/serials/lookup?q='.$a)->assertOk()->assertJsonCount(1, 'data');
        $this->actAs($this->staff(['products.view']));
        $this->getJson('/api/v1/operations/serials/lookup?q='.$a)->assertForbidden();
    }

    public function test_available_serials_for_the_cashier_picker(): void
    {
        $phone = $this->product('PH1', 'imei', ['warranty_months' => 12]);
        $laptop = $this->product('LAP1', 'serial');
        $a = self::imei('35000000000061');
        $b = self::imei('35000000000062');
        $this->adjust($phone, '2', [$a, $b])->assertCreated();
        $this->adjust($laptop, '1', ['5CD123XYZ'])->assertCreated();
        $this->sell([['product' => $phone, 'quantity' => '1', 'serials' => [$a]]])->assertCreated();
        $url = '/api/v1/operations/serials/available?warehouse='.$this->warehouse;
        $this->assertSame([$b, '5CD123XYZ'], array_column($this->getJson($url)->assertOk()->json('data'), 'serial'));
        $rows = $this->getJson($url.'&product='.$phone)->assertOk()->json('data');
        $this->assertSame([[$b, $phone, 12]], array_map(fn ($r) => [$r['serial'], $r['product']['public_id'], $r['product']['warranty_months']], $rows));
        $this->assertSame(['5CD123XYZ'], array_column($this->getJson($url.'&q=cd12')->assertOk()->json('data'), 'serial'));
        $this->assertSame([$b], array_column($this->getJson($url.'&q='.$b)->assertOk()->json('data'), 'serial'));
        $this->actAs($this->staff(['sales.create']));
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');
        $this->actAs($this->staff(['inventory.view']));
        $this->getJson($url)->assertOk();
        $this->actAs($this->staff(['products.view']));
        $this->getJson($url)->assertForbidden();
    }

    public function test_stock_count_blocks_serial_variance_but_allows_matching_counts(): void
    {
        $phone = $this->product('PH1');
        $a = self::imei('35000000000071');
        $b = self::imei('35000000000072');
        $this->adjust($phone, '2', [$a, $b])->assertCreated();
        $api = '/api/v1/operations/stock-counts';
        $count = $this->postJson($api, ['branch' => $this->branch, 'warehouse' => $this->warehouse, 'scope' => 'all', 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('public_id');
        $line = $this->putJson("$api/$count/lines", ['lines' => [['product' => $phone, 'counted_quantity' => '1']]])->assertOk()->json('lines.0');
        $this->assertSame('imei', $line['product']['serial_tracking']);
        $this->postJson("$api/$count/complete", ['idempotency_key' => (string) Str::uuid()])->assertUnprocessable()
            ->assertJsonPath('errors.lines.0', 'Adjust serial items with a stock adjustment that names the serial numbers: Phone PH1.');
        $this->assertSame('2.000', $this->balance($phone));
        $this->putJson("$api/$count/lines", ['lines' => [['product' => $phone, 'counted_quantity' => '2']]])->assertOk();
        $this->postJson("$api/$count/complete", ['idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->assertSame('2.000', $this->balance($phone));
        $this->assertInvariant();
    }

    public function test_serial_history_is_append_only(): void
    {
        $phone = $this->product('PH1');
        $this->adjust($phone, '1', [self::imei('35000000000081')])->assertCreated();
        $id = DB::table('product_serial_events')->value('id');
        try {
            DB::table('product_serial_events')->where('id', $id)->update(['type' => 'sold']);
            $this->fail('Serial events must be immutable.');
        } catch (QueryException) {
        }
        try {
            DB::table('product_serial_events')->where('id', $id)->delete();
            $this->fail('Serial events must not be deletable.');
        } catch (QueryException) {
        }
        $this->assertSame(1, DB::table('product_serial_events')->count());
    }

    public function test_units_sold_before_tracking_started_cannot_be_restocked_without_serials(): void
    {
        $this->standardPlan();
        $this->module('returns', true);
        $phone = $this->postJson(self::PRODUCTS, $this->productBody('OLD'))->assertCreated()->json('public_id');
        $this->adjust($phone, '1')->assertCreated();
        $sale = $this->sell([['product' => $phone, 'quantity' => '1']])->assertCreated()->json();
        $this->assertSame([], $sale['lines'][0]['serials']);
        // No stock left, so the product may start tracking IMEIs.
        $this->putJson(self::PRODUCTS.'/'.$phone, $this->productBody('OLD', ['version' => 1, 'serial_tracking' => 'imei']))->assertOk();
        $return = fn (array $line) => $this->postJson(self::SALES.'/'.$sale['public_id'].'/returns', ['idempotency_key' => (string) Str::uuid(), 'shift' => $this->shift(), 'reason' => 'Faulty unit', 'lines' => [$line]]);
        $return(['product' => $phone, 'quantity' => '1', 'restock' => true])->assertUnprocessable()->assertJsonValidationErrors('lines.0.restock');
        $return(['product' => $phone, 'quantity' => '1', 'restock' => false, 'serials' => [self::imei('35000000000091')]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.serials');
        $return(['product' => $phone, 'quantity' => '1', 'restock' => false])->assertCreated();
        $this->assertSame('0.000', $this->balance($phone));
        $this->assertInvariant();
    }

    public function test_held_carts_keep_the_chosen_serials(): void
    {
        $phone = $this->product('PH1');
        $a = self::imei('35000000000101');
        $this->postJson('/api/v1/operations/held-sales', ['branch' => $this->branch, 'name' => 'Ali', 'payload' => ['lines' => [['product' => $phone, 'quantity' => '1', 'serials' => [$a]]]]])->assertCreated();
        $held = $this->getJson('/api/v1/operations/held-sales?branch='.$this->branch)->assertOk()->json('0.payload');
        $this->assertSame([$a], json_decode($held, true)['lines'][0]['serials']);
    }
}
