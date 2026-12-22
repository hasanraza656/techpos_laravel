<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ModuleService;
use App\Services\TenantService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupplierPurchasingTest extends TestCase
{
    use RefreshDatabase;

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
        $this->tenant = app(TenantService::class)->create($this->owner, 'Kharidari Store');
        $this->branch = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->branchId = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('id');
        $this->warehouse = DB::table('warehouses')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->register = DB::table('registers')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->module('suppliers', true);
        $this->module('purchases', true);
        $this->actingAs($this->owner, 'web')->withHeader('X-Tenant-ID', $this->tenant->public_id);
    }

    private function module(string $key, ?bool $enabled): void
    {
        $feature = DB::table('features')->where('key', $key)->value('id');
        DB::table('tenant_feature_overrides')->where('tenant_id', $this->tenant->id)->where('feature_id', $feature)->delete();
        if ($enabled !== null) {
            DB::table('tenant_feature_overrides')->insert(['tenant_id' => $this->tenant->id, 'feature_id' => $feature, 'enabled' => $enabled]);
        }
    }

    private function product(string $sku = 'SKU1', string $type = 'standard', string $opening = '10.000'): string
    {
        $p = $this->postJson('/api/v1/operations/products', ['name' => 'Item '.$sku, 'sku' => $sku, 'type' => $type, 'unit' => $type === 'weighted' ? 'kg' : 'piece', 'cost_price' => '60.0000', 'selling_price' => '100.00', 'tax_rate' => '0.0000', 'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true, 'barcodes' => []])->assertCreated()->json('public_id');
        $this->postJson('/api/v1/operations/inventory/adjustments', ['branch' => $this->branch, 'warehouse' => $this->warehouse, 'product' => $p, 'quantity' => $opening, 'unit_cost' => '60.0000', 'type' => 'opening_stock', 'reason' => 'Initial count', 'idempotency_key' => (string) Str::uuid()])->assertCreated();

        return $p;
    }

    private function supplier(string $name = 'Hashim Distributors'): string
    {
        return $this->postJson('/api/v1/operations/suppliers', ['name' => $name, 'phone' => '0321'.random_int(1000000, 9999999), 'email' => 'sales@example.test', 'address' => 'Shah Alam Market'])
            ->assertCreated()->assertJsonPath('balance', '0.00')->assertJsonPath('name', $name)->json('public_id');
    }

    private function receive(string $supplier, array $lines, array $extra = [])
    {
        return $this->postJson('/api/v1/operations/goods-receipts', array_replace(['supplier' => $supplier, 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'lines' => $lines, 'idempotency_key' => (string) Str::uuid()], $extra));
    }

    private function order(string $supplier, array $lines, array $extra = [])
    {
        return $this->postJson('/api/v1/operations/purchase-orders', array_replace(['supplier' => $supplier, 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'lines' => $lines, 'idempotency_key' => (string) Str::uuid()], $extra));
    }

    private function pay(string $supplier, array $body)
    {
        return $this->postJson("/api/v1/operations/suppliers/$supplier/payments", array_replace(['branch' => $this->branch, 'method' => 'cash', 'amount' => '50.00', 'idempotency_key' => (string) Str::uuid()], $body));
    }

    private function adjust(string $supplier, array $body)
    {
        return $this->postJson("/api/v1/operations/suppliers/$supplier/ledger-adjustments", array_replace(['type' => 'adjustment', 'amount' => '10.00', 'note' => 'Correction agreed', 'idempotency_key' => (string) Str::uuid()], $body));
    }

    private function balance(string $supplier): string
    {
        return bcadd((string) DB::table('suppliers')->where('public_id', $supplier)->value('balance'), '0', 2);
    }

    /** [quantity, cost_value] of the product in the default warehouse. */
    private function stock(string $product): array
    {
        $row = DB::table('stock_balances')->where('product_id', DB::table('products')->where('public_id', $product)->value('id'))->first();

        return [bcadd((string) $row->quantity, '0', 3), bcadd((string) $row->cost_value, '0', 4)];
    }

    private function shift(?string $register = null, string $float = '1000.00'): string
    {
        return $this->postJson('/api/v1/operations/shifts', ['branch' => $this->branch, 'register' => $register ?? $this->register, 'opening_float' => $float, 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('public_id');
    }

    private function expected(): string
    {
        return $this->getJson('/api/v1/operations/bootstrap')->assertOk()->json('shift.expected_cash');
    }

    /** A staff member whose single role holds exactly these permissions, in the branch or tenant-wide. */
    private function staff(array $permissions, bool $tenantWide = false): User
    {
        $user = User::factory()->create();
        DB::table('tenant_users')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id]);
        $role = DB::table('roles')->insertGetId(['tenant_id' => $this->tenant->id, 'public_id' => (string) Str::uuid(), 'name' => 'Custom '.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);
        foreach (DB::table('permissions')->whereIn('key', $permissions)->pluck('id') as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        }
        DB::table('user_role_assignments')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'role_id' => $role, 'branch_id' => $tenantWide ? null : $this->branchId]);

        return $user;
    }

    private function actAs(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web');
    }

    private function staffShift(): string
    {
        $register = (string) Str::uuid();
        DB::table('registers')->insert(['public_id' => $register, 'tenant_id' => $this->tenant->id, 'branch_id' => $this->branchId, 'name' => 'Counter '.Str::random(4), 'active' => true]);

        return $this->shift($register, '0.00');
    }

    public function test_catalog_entitles_every_plan_and_wires_dependencies_roles_and_bootstrap(): void
    {
        $this->assertSame(['inventory', 'suppliers'], json_decode(DB::table('features')->where('key', 'purchases')->value('dependencies'), true));
        foreach (['suppliers', 'purchases'] as $key) {
            $feature = DB::table('features')->where('key', $key)->value('id');
            foreach (['free', 'standard', 'premium'] as $plan) {
                $this->assertDatabaseHas('feature_entitlements', ['plan_id' => DB::table('plans')->where('key', $plan)->value('id'), 'feature_id' => $feature]);
            }
        }
        $listing = collect(app(ModuleService::class)->listing($this->tenant->id))->keyBy('key');
        $this->assertSame('available', $listing['suppliers']['availability']);
        $this->assertSame('available', $listing['purchases']['availability']);
        $boot = $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('modules.suppliers', true)->assertJsonPath('modules.purchases', true);
        foreach (['suppliers.view', 'suppliers.manage', 'purchases.pay', 'purchases.create', 'purchases.receive'] as $key) {
            $this->assertContains($key, $boot->json('branches.0.permissions'));
        }
        $roles = DB::table('roles as r')->join('role_permissions as rp', 'rp.role_id', '=', 'r.id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->where('r.tenant_id', $this->tenant->id)
            ->where(fn ($q) => $q->where('p.key', 'like', 'suppliers.%')->orWhere('p.key', 'like', 'purchases.%'))->get(['r.name', 'p.key'])->groupBy('name')->map(fn ($g) => $g->pluck('key')->sort()->values()->all());
        $this->assertSame(['purchases.create', 'purchases.receive', 'suppliers.manage', 'suppliers.view'], $roles['Purchasing Officer']);
        $this->assertSame(['purchases.receive', 'suppliers.view'], $roles['Inventory Manager']);
        $this->assertSame(['purchases.receive', 'suppliers.view'], $roles['Branch Manager']);
        $this->assertSame(['purchases.pay', 'suppliers.view'], $roles['Accountant']);
        $this->assertCount(5, $roles['Business Admin']);
        $this->assertArrayNotHasKey('Cashier', $roles->all());
        $this->assertArrayNotHasKey('Sales Manager', $roles->all());
    }

    public function test_modules_are_off_by_default_and_gate_each_workflow(): void
    {
        $p = $this->product();
        $supplier = $this->supplier();
        $this->module('suppliers', null);
        $this->module('purchases', null);
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('modules.suppliers', false)->assertJsonPath('modules.purchases', false);
        $this->getJson('/api/v1/operations/suppliers')->assertForbidden();
        // Suppliers alone: directory, payments and statements work; purchasing does not.
        $this->module('suppliers', true);
        $this->getJson('/api/v1/operations/suppliers')->assertOk()->assertJsonPath('data.0.public_id', $supplier);
        $this->adjust($supplier, ['type' => 'opening_balance', 'amount' => '100.00', 'note' => null])->assertCreated();
        $this->pay($supplier, ['method' => 'bank_transfer', 'reference' => 'IBFT-1001', 'branch' => null])->assertCreated();
        $this->receive($supplier, [['product' => $p, 'quantity' => '1.000', 'unit_cost' => '50.0000']])->assertForbidden();
        $this->order($supplier, [['product' => $p, 'quantity' => '1.000', 'unit_cost' => '50.0000']])->assertForbidden();
        $this->getJson('/api/v1/operations/purchase-orders')->assertForbidden();
        $this->getJson('/api/v1/operations/goods-receipts')->assertForbidden();
        // Purchasing requested but suppliers off: the dependency resolves it off too.
        $this->module('purchases', true);
        $this->module('suppliers', false);
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('modules.purchases', false);
        $this->receive($supplier, [['product' => $p, 'quantity' => '1.000', 'unit_cost' => '50.0000']])->assertForbidden();
        $this->pay($supplier, ['method' => 'bank_transfer', 'reference' => 'IBFT-1002', 'branch' => null])->assertForbidden();
        $this->getJson("/api/v1/operations/suppliers/$supplier/ledger")->assertForbidden();
        $this->postJson('/api/v1/operations/suppliers', ['name' => 'Blocked'])->assertForbidden();
        // The dependency is enforced when toggling from the Modules screen too.
        $this->module('purchases', null);
        $this->putJson('/api/v1/modules/purchases', ['enabled' => true])->assertUnprocessable()->assertJsonValidationErrors('module');
        $this->assertFalse(DB::table('tenant_feature_overrides')->where('tenant_id', $this->tenant->id)->where('feature_id', DB::table('features')->where('key', 'purchases')->value('id'))->where('enabled', true)->exists());
        $this->module('suppliers', true);
        $this->module('purchases', true);
        $this->receive($supplier, [['product' => $p, 'quantity' => '1.000', 'unit_cost' => '50.0000']])->assertCreated();
        $this->assertSame('100.00', $this->balance($supplier));
    }

    public function test_receipt_without_order_adds_stock_at_weighted_cost_and_raises_payable(): void
    {
        $p = $this->product();
        $loose = $this->product('DAL', 'weighted', '5.000');
        $supplier = $this->supplier();
        $this->assertSame(['10.000', '600.0000'], $this->stock($p));
        $this->receive($supplier, [['product' => $p, 'quantity' => '1.500', 'unit_cost' => '80.0000']])->assertUnprocessable()->assertJsonValidationErrors('lines.0.quantity');
        $doc = $this->receive($supplier, [['product' => $p, 'quantity' => '10.000', 'unit_cost' => '80.0000'], ['product' => $loose, 'quantity' => '2.500', 'unit_cost' => '120.5000']], ['supplier_invoice_reference' => 'INV-778', 'supplier_invoice_date' => '2026-12-20', 'note' => 'Morning delivery'])
            ->assertCreated()
            ->assertJsonPath('total', '1101.25')->assertJsonPath('payment', null)->assertJsonPath('purchase_order', null)
            ->assertJsonPath('supplier.public_id', $supplier)->assertJsonPath('supplier.balance_before', '0.00')->assertJsonPath('supplier.balance_after', '1101.25')
            ->assertJsonPath('lines.0.product.public_id', $p)->assertJsonPath('lines.0.quantity', '10.000')->assertJsonPath('lines.0.unit_cost', '80.0000')->assertJsonPath('lines.0.line_total', '800.00')
            ->assertJsonPath('lines.1.line_total', '301.25')->assertJsonPath('supplier_invoice_reference', 'INV-778')->assertJsonPath('supplier_invoice_date', '2026-12-20')
            ->json();
        $this->assertMatchesRegularExpression('/^TP-GRN-\d{6}-[0-9A-F]{32}$/', $doc['number']);
        // (10 x 60 + 10 x 80) / 20 = 70 average.
        $this->assertSame(['20.000', '1400.0000'], $this->stock($p));
        $this->assertSame(['7.500', '601.2500'], $this->stock($loose));
        $this->assertSame('1101.25', $this->balance($supplier));
        $movement = DB::table('inventory_movements')->where('source_type', 'goods_receipt')->where('product_id', DB::table('products')->where('public_id', $p)->value('id'))->first();
        $this->assertSame($doc['public_id'], $movement->source_id);
        $this->assertSame('goods_receipt', $movement->type);
        $this->getJson('/api/v1/operations/goods-receipts/'.$doc['public_id'])->assertOk()->assertExactJson($doc);
        $this->getJson('/api/v1/operations/goods-receipts')->assertOk()->assertJsonPath('data.0.public_id', $doc['public_id'])->assertJsonPath('data.0.total', '1101.25')->assertJsonPath('data.0.supplier.public_id', $supplier);
        $this->getJson("/api/v1/operations/suppliers/$supplier/ledger")->assertOk()->assertJsonPath('entries.0.type', 'purchase')->assertJsonPath('entries.0.amount', '1101.25')
            ->assertJsonPath('entries.0.goods_receipt.number', $doc['number'])->assertJsonPath('supplier.balance', '1101.25');
        $this->getJson("/api/v1/operations/suppliers/$supplier/product-costs?product=$p")->assertOk()->assertJsonPath('last_unit_cost', '80.0000');
        $this->getJson("/api/v1/operations/suppliers/$supplier/product-costs?product=".$this->product('NEW'))->assertOk()->assertExactJson(['last_unit_cost' => null, 'last_received_at' => null]);
        $this->getJson('/api/v1/operations/suppliers?q=Hashim')->assertOk()->assertJsonPath('data.0.balance', '1101.25');
    }

    public function test_receipt_with_immediate_payment_nets_the_balance_in_one_transaction(): void
    {
        $p = $this->product();
        $supplier = $this->supplier();
        $this->adjust($supplier, ['type' => 'opening_balance', 'amount' => '100.00', 'note' => null])->assertCreated();
        $line = [['product' => $p, 'quantity' => '5.000', 'unit_cost' => '100.0000']];
        // Rejected payments roll the whole receipt back: no stock, no payable.
        $this->receive($supplier, $line, ['payment' => ['method' => 'bank_transfer', 'amount' => '300.00']])->assertUnprocessable()->assertJsonValidationErrors('payment.reference');
        $this->receive($supplier, $line, ['payment' => ['method' => 'bank_transfer', 'amount' => '600.01', 'reference' => 'IBFT-1']])->assertUnprocessable()->assertJsonValidationErrors('payment.amount');
        $this->receive($supplier, $line, ['payment' => ['method' => 'cash', 'amount' => '100.00']])->assertUnprocessable()->assertJsonValidationErrors('payment.method');
        $this->assertSame(['10.000', '600.0000'], $this->stock($p));
        $this->assertDatabaseCount('goods_receipts', 0);
        $this->assertSame('100.00', $this->balance($supplier));
        $doc = $this->receive($supplier, $line, ['payment' => ['method' => 'bank_transfer', 'amount' => '300.00', 'reference' => 'IBFT-2001']])->assertCreated()
            ->assertJsonPath('total', '500.00')->assertJsonPath('supplier.balance_before', '100.00')->assertJsonPath('supplier.balance_after', '300.00')
            ->assertJsonPath('payment.method', 'bank_transfer')->assertJsonPath('payment.amount', '300.00')->assertJsonPath('payment.reference', 'IBFT-2001')->json();
        $this->assertSame('300.00', $this->balance($supplier));
        $rows = DB::table('supplier_ledger')->orderBy('id')->get();
        $this->assertSame(['opening_balance', 'purchase', 'payment'], $rows->pluck('type')->all());
        $this->assertSame(['100.00', '600.00', '300.00'], $rows->map(fn ($r) => bcadd((string) $r->balance_after, '0', 2))->all());
        $grn = DB::table('goods_receipts')->where('public_id', $doc['public_id'])->value('id');
        $this->assertSame([null, $grn, $grn], $rows->pluck('goods_receipt_id')->all());
        // Cash on delivery comes out of the receiver's own open drawer.
        $shift = $this->shift();
        $this->receive($supplier, [['product' => $p, 'quantity' => '1.000', 'unit_cost' => '200.0000']], ['payment' => ['method' => 'cash', 'amount' => '250.00']])->assertCreated()
            ->assertJsonPath('supplier.balance_before', '300.00')->assertJsonPath('supplier.balance_after', '250.00')->assertJsonPath('payment.method', 'cash');
        $this->assertSame(DB::table('register_shifts')->where('public_id', $shift)->value('id'), DB::table('supplier_ledger')->orderByDesc('id')->value('shift_id'));
        $this->assertSame('750.00', $this->expected());
    }

    public function test_receipts_against_an_order_track_received_quantities_and_status(): void
    {
        $a = $this->product('A');
        $b = $this->product('B');
        $supplier = $this->supplier();
        $po = $this->order($supplier, [['product' => $a, 'quantity' => '10.000', 'unit_cost' => '50.0000'], ['product' => $b, 'quantity' => '5.000', 'unit_cost' => '20.0000']], ['reference' => 'Quote 42', 'expected_date' => '2026-12-30'])
            ->assertCreated()->assertJsonPath('status', 'draft')->assertJsonPath('version', 1)->assertJsonPath('total_ordered', '600.00')->assertJsonPath('lines.0.line_total', '500.00')->json();
        $this->assertMatchesRegularExpression('/^TP-PO-\d{6}-[0-9A-F]{32}$/', $po['number']);
        [$la, $lb] = [$po['lines'][0]['public_id'], $po['lines'][1]['public_id']];
        $lineA = fn (string $q) => ['product' => $a, 'quantity' => $q, 'unit_cost' => '50.0000', 'purchase_order_line' => $la];
        // A draft cannot receive goods yet.
        $this->receive($supplier, [$lineA('4.000')], ['purchase_order' => $po['public_id']])->assertUnprocessable()->assertJsonValidationErrors('purchase_order');
        $this->postJson('/api/v1/operations/purchase-orders/'.$po['public_id'].'/place')->assertOk()->assertJsonPath('status', 'ordered')->assertJsonPath('version', 2);
        $this->postJson('/api/v1/operations/purchase-orders/'.$po['public_id'].'/place')->assertOk()->assertJsonPath('status', 'ordered')->assertJsonPath('version', 2);
        // Mismatches are refused.
        $other = $this->supplier('Other Supplier');
        $this->receive($other, [$lineA('4.000')], ['purchase_order' => $po['public_id']])->assertUnprocessable()->assertJsonValidationErrors('purchase_order');
        $this->receive($supplier, [['product' => $b] + $lineA('4.000')], ['purchase_order' => $po['public_id']])->assertUnprocessable()->assertJsonValidationErrors('lines.0.purchase_order_line');
        $this->receive($supplier, [$lineA('4.000')])->assertUnprocessable()->assertJsonValidationErrors('lines.0.purchase_order_line');
        $first = $this->receive($supplier, [$lineA('4.000')], ['purchase_order' => $po['public_id']])->assertCreated()->assertJsonPath('purchase_order.public_id', $po['public_id'])->assertJsonPath('lines.0.purchase_order_line', $la)->json('public_id');
        $this->getJson('/api/v1/operations/purchase-orders/'.$po['public_id'])->assertOk()->assertJsonPath('status', 'partially_received')
            ->assertJsonPath('lines.0.quantity_received', '4.000')->assertJsonPath('lines.1.quantity_received', '0.000')->assertJsonPath('total_received_value', '200.00')->assertJsonPath('goods_receipts.0.public_id', $first);
        // Over-receiving is allowed; an unlinked extra line rides along without touching the order.
        $c = $this->product('C');
        $this->receive($supplier, [$lineA('7.000'), ['product' => $b, 'quantity' => '5.000', 'unit_cost' => '21.0000', 'purchase_order_line' => $lb], ['product' => $c, 'quantity' => '1.000', 'unit_cost' => '9.0000']], ['purchase_order' => $po['public_id']])
            ->assertCreated()->assertJsonPath('total', '464.00');
        $doc = $this->getJson('/api/v1/operations/purchase-orders/'.$po['public_id'])->assertOk()->assertJsonPath('status', 'received')
            ->assertJsonPath('lines.0.quantity_received', '11.000')->assertJsonPath('lines.1.quantity_received', '5.000')->json();
        $this->assertCount(2, $doc['goods_receipts']);
        $this->assertSame(['21.000', '1150.0000'], $this->stock($a));
        $this->assertSame('664.00', $this->balance($supplier));
        $this->receive($supplier, [$lineA('1.000')], ['purchase_order' => $po['public_id']])->assertUnprocessable()->assertJsonValidationErrors('purchase_order');
        $this->postJson('/api/v1/operations/purchase-orders/'.$po['public_id'].'/cancel', ['reason' => 'No longer needed'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson('/api/v1/operations/purchase-orders?status=received')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.lines_count', 2)
            ->assertJsonPath('data.0.total_ordered', '600.00')->assertJsonPath('data.0.total_received_value', '650.00')->assertJsonPath('data.0.supplier.public_id', $supplier);
        $this->getJson('/api/v1/operations/purchase-orders?status=draft')->assertOk()->assertJsonPath('total', 0);
        $this->getJson("/api/v1/operations/purchase-orders?supplier=$other")->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/operations/goods-receipts?purchase_order='.$po['public_id'])->assertOk()->assertJsonPath('total', 2);
    }

    public function test_cancelled_order_refuses_further_receipts_and_keeps_earlier_ones(): void
    {
        $a = $this->product('A');
        $supplier = $this->supplier();
        $po = $this->order($supplier, [['product' => $a, 'quantity' => '10.000', 'unit_cost' => '50.0000']])->assertCreated()->json();
        $this->postJson('/api/v1/operations/purchase-orders/'.$po['public_id'].'/place')->assertOk();
        $line = ['product' => $a, 'quantity' => '3.000', 'unit_cost' => '50.0000', 'purchase_order_line' => $po['lines'][0]['public_id']];
        $this->receive($supplier, [$line], ['purchase_order' => $po['public_id']])->assertCreated();
        $this->postJson('/api/v1/operations/purchase-orders/'.$po['public_id'].'/cancel', ['reason' => 'no'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson('/api/v1/operations/purchase-orders/'.$po['public_id'].'/cancel', ['reason' => 'Supplier ran out of stock'])->assertOk()
            ->assertJsonPath('status', 'cancelled')->assertJsonPath('cancel_reason', 'Supplier ran out of stock')->assertJsonPath('lines.0.quantity_received', '3.000');
        $this->postJson('/api/v1/operations/purchase-orders/'.$po['public_id'].'/cancel', ['reason' => 'Supplier ran out of stock'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson('/api/v1/operations/purchase-orders/'.$po['public_id'].'/place')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->receive($supplier, [$line], ['purchase_order' => $po['public_id']])->assertUnprocessable()->assertJsonValidationErrors('purchase_order');
        $this->assertSame(['13.000', '750.0000'], $this->stock($a));
        $this->assertSame('150.00', $this->balance($supplier));
        $this->assertDatabaseCount('goods_receipts', 1);
    }

    public function test_only_drafts_are_editable_and_stale_versions_conflict(): void
    {
        $a = $this->product('A');
        $b = $this->product('B');
        $supplier = $this->supplier();
        $po = $this->order($supplier, [['product' => $a, 'quantity' => '10.000', 'unit_cost' => '50.0000']])->assertCreated()->json();
        $this->order($supplier, [['product' => $a, 'quantity' => '1.000', 'unit_cost' => '1.0000'], ['product' => $a, 'quantity' => '2.000', 'unit_cost' => '1.0000']])->assertUnprocessable()->assertJsonValidationErrors('lines.0.product');
        $this->order($supplier, [['product' => $a, 'quantity' => '1.500', 'unit_cost' => '1.0000']])->assertUnprocessable()->assertJsonValidationErrors('lines.0.quantity');
        $body = ['supplier' => $supplier, 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'reference' => 'Revised', 'lines' => [['product' => $b, 'quantity' => '4.000', 'unit_cost' => '25.5000']]];
        $edited = $this->putJson('/api/v1/operations/purchase-orders/'.$po['public_id'], $body + ['version' => 1])->assertOk()
            ->assertJsonPath('version', 2)->assertJsonPath('reference', 'Revised')->assertJsonPath('total_ordered', '102.00')->assertJsonPath('lines.0.product.public_id', $b)->json();
        $this->assertCount(1, $edited['lines']);
        $this->assertSame(1, DB::table('purchase_order_lines')->count());
        $this->putJson('/api/v1/operations/purchase-orders/'.$po['public_id'], $body + ['version' => 1])->assertConflict();
        $this->putJson('/api/v1/operations/purchase-orders/'.$po['public_id'], $body)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->postJson('/api/v1/operations/purchase-orders/'.$po['public_id'].'/place')->assertOk()->assertJsonPath('version', 3);
        $this->putJson('/api/v1/operations/purchase-orders/'.$po['public_id'], $body + ['version' => 3])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('4.000', bcadd((string) DB::table('purchase_order_lines')->value('quantity_ordered'), '0', 3));
    }

    public function test_payments_use_own_shift_for_cash_need_references_otherwise_and_are_capped(): void
    {
        $supplier = $this->supplier();
        $this->adjust($supplier, ['type' => 'opening_balance', 'amount' => '1000.00', 'note' => null])->assertCreated();
        $this->travelTo(Carbon::parse('2026-12-21 23:10:00', 'UTC'));
        $this->pay($supplier, ['branch' => null])->assertUnprocessable()->assertJsonValidationErrors('branch');
        $this->pay($supplier, [])->assertUnprocessable()->assertJsonValidationErrors('shift');
        $shift = $this->shift();
        $doc = $this->pay($supplier, ['shift' => $shift, 'amount' => '200.00', 'note' => 'Weekly settlement'])->assertCreated()
            ->assertJsonPath('payment.amount', '200.00')->assertJsonPath('payment.method', 'cash')->assertJsonPath('payment.balance_before', '1000.00')->assertJsonPath('payment.balance_after', '800.00')
            ->assertJsonPath('payment.supplier.public_id', $supplier)->assertJsonPath('payment.note', 'Weekly settlement')->json('payment');
        $this->assertArrayNotHasKey('receipt_number', $doc);
        // Karachi business day, not the UTC date.
        $this->assertMatchesRegularExpression('/^TP-SPAY-261222-[0-9A-F]{32}$/', $doc['number']);
        $this->assertSame('800.00', $this->expected());
        $this->pay($supplier, ['method' => 'bank_transfer', 'branch' => null])->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->pay($supplier, ['method' => 'bank_transfer', 'branch' => null, 'reference' => 'IB7'])->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->pay($supplier, ['method' => 'external_card', 'branch' => null, 'reference' => 'CARD-1234', 'amount' => '100.00'])->assertCreated()->assertJsonPath('payment.branch', null)->assertJsonPath('payment.balance_after', '700.00');
        $this->pay($supplier, ['shift' => $shift, 'amount' => '700.01'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->pay($supplier, ['shift' => $shift, 'amount' => '0.00'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertSame('800.00', $this->expected());
        // Bank payments do not touch the drawer.
        $this->postJson("/api/v1/operations/shifts/$shift/close", ['actual_cash' => '800.00', 'idempotency_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('expected_cash', '800.00')->assertJsonPath('cash_difference', '0.00');
        $this->pay($supplier, ['shift' => $shift])->assertUnprocessable()->assertJsonValidationErrors('shift');
        // Another person's shift cannot pay out.
        $payer = $this->staff(['purchases.pay', 'sales.create']);
        $this->actAs($payer);
        $staffShift = $this->staffShift();
        $this->actAs($this->owner);
        $this->pay($supplier, ['shift' => $staffShift])->assertForbidden();
        $this->actAs($payer);
        $this->pay($supplier, ['shift' => $staffShift, 'amount' => '0.50'])->assertCreated()->assertJsonPath('payment.balance_after', '699.50');
        $this->assertSame('699.50', $this->balance($supplier));
        $this->travelBack();
    }

    public function test_opening_balance_only_once_and_adjustments_never_go_negative(): void
    {
        $supplier = $this->supplier();
        $this->adjust($supplier, ['type' => 'opening_balance', 'amount' => '-5.00', 'note' => null])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->adjust($supplier, ['type' => 'opening_balance', 'amount' => '500.00', 'note' => null])->assertCreated()->assertJsonPath('balance', '500.00')->assertJsonPath('entry.type', 'opening_balance');
        $this->adjust($supplier, ['type' => 'opening_balance', 'amount' => '100.00', 'note' => null])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->adjust($supplier, ['amount' => '-500.01'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->adjust($supplier, ['amount' => '0.00'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->adjust($supplier, ['note' => 'tiny'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->adjust($supplier, ['amount' => '-120.00', 'note' => 'Rate difference credit'])->assertCreated()->assertJsonPath('balance', '380.00')->assertJsonPath('entry.amount', '-120.00')->assertJsonPath('entry.note', 'Rate difference credit');
        $this->adjust($supplier, ['amount' => '-380.00', 'note' => 'Written off settlement'])->assertCreated()->assertJsonPath('balance', '0.00');
        $this->assertSame('0.00', $this->balance($supplier));
    }

    public function test_statement_reports_opening_closing_and_running_balances_for_the_range(): void
    {
        $p = $this->product();
        $supplier = $this->supplier();
        $this->travelTo(Carbon::parse('2026-11-01 09:00:00', 'UTC'));
        $this->adjust($supplier, ['type' => 'opening_balance', 'amount' => '500.00', 'note' => null])->assertCreated();
        $this->travelTo(Carbon::parse('2026-11-10 09:00:00', 'UTC'));
        $grn = $this->receive($supplier, [['product' => $p, 'quantity' => '3.000', 'unit_cost' => '100.0000']])->assertCreated()->json();
        $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'UTC'));
        $this->pay($supplier, ['method' => 'bank_transfer', 'branch' => null, 'reference' => 'IBFT-555', 'amount' => '200.00'])->assertCreated();
        $range = $this->getJson("/api/v1/operations/suppliers/$supplier/ledger?from=2026-11-05&to=2026-11-15")->assertOk()
            ->assertJsonPath('opening_balance', '500.00')->assertJsonPath('closing_balance', '800.00')->assertJsonPath('total', 1)
            ->assertJsonPath('entries.0.type', 'purchase')->assertJsonPath('entries.0.goods_receipt.public_id', $grn['public_id'])->assertJsonPath('entries.0.branch', DB::table('branches')->where('id', $this->branchId)->value('name'))
            ->assertJsonPath('entries.0.actor', 'Owner Person')->assertJsonPath('supplier.balance', '600.00')->json();
        $this->assertSame(['public_id', 'name', 'phone', 'balance'], array_keys($range['supplier']));
        $this->assertSame(['public_id', 'type', 'amount', 'balance_after', 'method', 'reference', 'note', 'goods_receipt', 'branch', 'actor', 'created_at'], array_keys($range['entries'][0]));
        $all = $this->getJson("/api/v1/operations/suppliers/$supplier/ledger?from=2026-10-01&to=2026-11-30")->assertOk()->assertJsonPath('opening_balance', '0.00')->assertJsonPath('closing_balance', '600.00')->json('entries');
        $this->assertSame(['500.00', '800.00', '600.00'], array_column($all, 'balance_after'));
        $this->assertSame(['500.00', '300.00', '-200.00'], array_column($all, 'amount'));
        $this->getJson("/api/v1/operations/suppliers/$supplier/ledger?from=2026-11-15&to=2026-11-05")->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->travelBack();
    }

    public function test_idempotent_retries_return_the_original_and_conflicting_reuse_is_409(): void
    {
        $p = $this->product();
        $supplier = $this->supplier();
        $grnBody = ['supplier' => $supplier, 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'lines' => [['product' => $p, 'quantity' => '2.000', 'unit_cost' => '70.0000']], 'payment' => ['method' => 'bank_transfer', 'amount' => '40.00', 'reference' => 'IBFT-9'], 'idempotency_key' => (string) Str::uuid()];
        $first = $this->postJson('/api/v1/operations/goods-receipts', $grnBody)->assertCreated()->json();
        $this->assertSame($first, $this->postJson('/api/v1/operations/goods-receipts', $grnBody)->assertCreated()->json());
        $this->postJson('/api/v1/operations/goods-receipts', ['note' => 'changed'] + $grnBody)->assertConflict();
        $this->assertSame(['12.000', '740.0000'], $this->stock($p));
        $this->assertDatabaseCount('supplier_ledger', 2);
        $this->assertSame('100.00', $this->balance($supplier));
        // A receipt key cannot be reused for a payment, nor a payment key for a receipt.
        $this->pay($supplier, ['method' => 'bank_transfer', 'branch' => null, 'reference' => 'IBFT-10', 'idempotency_key' => $grnBody['idempotency_key']])->assertConflict();
        $payBody = ['method' => 'bank_transfer', 'branch' => null, 'reference' => 'IBFT-11', 'amount' => '30.00', 'idempotency_key' => (string) Str::uuid()];
        $payment = $this->pay($supplier, $payBody)->assertCreated()->json();
        $this->assertSame($payment, $this->pay($supplier, $payBody)->assertCreated()->json());
        $this->pay($supplier, ['amount' => '31.00'] + $payBody)->assertConflict();
        $this->postJson('/api/v1/operations/goods-receipts', ['idempotency_key' => $payBody['idempotency_key']] + $grnBody)->assertConflict();
        $adjust = ['amount' => '-10.00', 'note' => 'Rounding waiver', 'idempotency_key' => (string) Str::uuid()];
        $entry = $this->adjust($supplier, $adjust)->assertCreated()->json();
        $this->assertSame($entry, $this->adjust($supplier, $adjust)->assertCreated()->json());
        $this->adjust($supplier, ['idempotency_key' => $payBody['idempotency_key']])->assertConflict();
        $this->assertSame('60.00', $this->balance($supplier));
        // Purchase orders.
        $poBody = ['supplier' => $supplier, 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'lines' => [['product' => $p, 'quantity' => '5.000', 'unit_cost' => '70.0000']], 'idempotency_key' => (string) Str::uuid()];
        $po = $this->postJson('/api/v1/operations/purchase-orders', $poBody)->assertCreated()->json();
        $this->postJson('/api/v1/operations/purchase-orders', $poBody)->assertCreated()->assertJsonPath('public_id', $po['public_id']);
        $this->postJson('/api/v1/operations/purchase-orders', ['reference' => 'other'] + $poBody)->assertConflict();
        $this->assertDatabaseCount('purchase_orders', 1);
        // Same key from a different user is a conflict, not a replay.
        $this->actAs($this->staff(['purchases.receive', 'purchases.create', 'purchases.pay'], true));
        $this->postJson('/api/v1/operations/goods-receipts', $grnBody)->assertConflict();
        $this->postJson('/api/v1/operations/purchase-orders', $poBody)->assertConflict();
        $this->pay($supplier, $payBody)->assertConflict();
        $this->assertDatabaseCount('goods_receipts', 1);
    }

    public function test_each_permission_gates_its_own_workflow(): void
    {
        $p = $this->product();
        $supplier = $this->supplier();
        $this->adjust($supplier, ['type' => 'opening_balance', 'amount' => '500.00', 'note' => null])->assertCreated();
        $line = [['product' => $p, 'quantity' => '1.000', 'unit_cost' => '60.0000']];
        $bank = ['method' => 'bank_transfer', 'branch' => null, 'reference' => 'IBFT-123', 'amount' => '10.00'];
        $po = $this->order($supplier, $line)->assertCreated()->json('public_id');

        $nobody = $this->staff(['sales.create', 'products.view']);
        $this->actAs($nobody);
        $this->getJson('/api/v1/operations/suppliers')->assertForbidden();
        $this->getJson('/api/v1/operations/purchase-orders')->assertForbidden();
        $this->getJson('/api/v1/operations/goods-receipts')->assertForbidden();

        $viewer = $this->staff(['suppliers.view']);
        $this->actAs($viewer);
        $this->getJson('/api/v1/operations/suppliers')->assertOk()->assertJsonPath('data.0.public_id', $supplier);
        $this->postJson('/api/v1/operations/suppliers', ['name' => 'Nope'])->assertForbidden();
        $this->getJson("/api/v1/operations/suppliers/$supplier/ledger")->assertForbidden();
        $this->pay($supplier, $bank)->assertForbidden();
        $this->adjust($supplier, [])->assertForbidden();
        $this->getJson('/api/v1/operations/purchase-orders')->assertForbidden();
        $this->getJson("/api/v1/operations/purchase-orders/$po")->assertForbidden();
        $this->receive($supplier, $line)->assertForbidden();
        $this->getJson("/api/v1/operations/suppliers/$supplier/product-costs?product=$p")->assertForbidden();

        // suppliers.manage edits the shared directory only with a tenant-wide grant.
        $this->actAs($this->staff(['suppliers.manage']));
        $this->postJson('/api/v1/operations/suppliers', ['name' => 'Branch only'])->assertForbidden();
        $this->actAs($this->staff(['suppliers.manage'], true));
        $created = $this->postJson('/api/v1/operations/suppliers', ['name' => 'Tenant wide', 'phone' => '0300-1112223'])->assertCreated()->json('public_id');
        $this->putJson("/api/v1/operations/suppliers/$created", ['name' => 'Tenant wide renamed', 'notes' => 'Calls on Mondays'])->assertOk()->assertJsonPath('name', 'Tenant wide renamed')->assertJsonPath('phone', null);
        $this->postJson('/api/v1/operations/suppliers', ['name' => 'Dupe', 'phone' => DB::table('suppliers')->where('public_id', $supplier)->value('phone')])->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->getJson("/api/v1/operations/suppliers/$supplier/ledger")->assertForbidden();

        $this->actAs($this->staff(['purchases.pay']));
        $this->getJson('/api/v1/operations/suppliers')->assertOk();
        $this->getJson("/api/v1/operations/suppliers/$supplier/ledger")->assertOk()->assertJsonPath('supplier.balance', '500.00');
        $this->pay($supplier, $bank)->assertCreated();
        $this->pay($supplier, $bank + ['branch' => $this->branch])->assertCreated();
        $this->adjust($supplier, [])->assertCreated();
        $this->order($supplier, $line)->assertForbidden();
        $this->receive($supplier, $line)->assertForbidden();
        $this->getJson('/api/v1/operations/purchase-orders')->assertForbidden();
        $this->getJson("/api/v1/operations/suppliers/$supplier/product-costs?product=$p")->assertForbidden();

        $this->actAs($this->staff(['purchases.create']));
        $mine = $this->order($supplier, $line)->assertCreated()->json('public_id');
        $this->postJson("/api/v1/operations/purchase-orders/$mine/place")->assertOk();
        $this->postJson("/api/v1/operations/purchase-orders/$po/cancel", ['reason' => 'Duplicate order'])->assertOk();
        $this->getJson('/api/v1/operations/purchase-orders')->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/api/v1/operations/suppliers')->assertOk();
        $this->getJson("/api/v1/operations/suppliers/$supplier/product-costs?product=$p")->assertOk();
        $this->receive($supplier, $line)->assertForbidden();
        $this->getJson('/api/v1/operations/goods-receipts')->assertForbidden();
        $this->getJson("/api/v1/operations/suppliers/$supplier/ledger")->assertForbidden();

        $this->actAs($this->staff(['purchases.receive']));
        $grn = $this->receive($supplier, $line)->assertCreated()->json('public_id');
        $this->getJson("/api/v1/operations/goods-receipts/$grn")->assertOk();
        $this->getJson('/api/v1/operations/goods-receipts')->assertOk()->assertJsonPath('total', 1);
        $this->getJson("/api/v1/operations/purchase-orders/$mine")->assertOk();
        $this->order($supplier, $line)->assertForbidden();
        $this->postJson("/api/v1/operations/purchase-orders/$mine/cancel", ['reason' => 'Not allowed'])->assertForbidden();
        $this->pay($supplier, $bank)->assertForbidden();
        $this->getJson("/api/v1/operations/suppliers/$supplier/ledger")->assertForbidden();
    }

    public function test_other_tenants_suppliers_orders_and_receipts_are_not_reachable(): void
    {
        $p = $this->product();
        $mine = $this->supplier();
        $otherOwner = User::factory()->create();
        $other = app(TenantService::class)->create($otherOwner, 'Other shop');
        $otherBranch = DB::table('branches')->where('tenant_id', $other->id)->first();
        $otherWarehouse = DB::table('warehouses')->where('tenant_id', $other->id)->value('id');
        $foreign = (string) Str::uuid();
        $foreignId = DB::table('suppliers')->insertGetId(['tenant_id' => $other->id, 'public_id' => $foreign, 'name' => 'Foreign', 'balance' => '300.00', 'created_at' => now(), 'updated_at' => now()]);
        $foreignPo = (string) Str::uuid();
        DB::table('purchase_orders')->insert(['tenant_id' => $other->id, 'public_id' => $foreignPo, 'number' => 'TP-PO-X', 'supplier_id' => $foreignId, 'branch_id' => $otherBranch->id, 'warehouse_id' => $otherWarehouse, 'status' => 'ordered', 'created_by' => $otherOwner->id, 'idempotency_key' => (string) Str::uuid(), 'payload_hash' => str_repeat('0', 64), 'created_at' => now(), 'updated_at' => now()]);
        $foreignGrn = (string) Str::uuid();
        DB::table('goods_receipts')->insert(['tenant_id' => $other->id, 'public_id' => $foreignGrn, 'number' => 'TP-GRN-X', 'supplier_id' => $foreignId, 'branch_id' => $otherBranch->id, 'warehouse_id' => $otherWarehouse, 'received_by' => $otherOwner->id, 'idempotency_key' => (string) Str::uuid(), 'payload_hash' => str_repeat('0', 64), 'created_at' => now()]);
        $line = [['product' => $p, 'quantity' => '1.000', 'unit_cost' => '60.0000']];

        $this->getJson("/api/v1/operations/suppliers/$foreign/ledger")->assertNotFound();
        $this->pay($foreign, ['method' => 'bank_transfer', 'branch' => null, 'reference' => 'IBFT-1'])->assertNotFound();
        $this->adjust($foreign, [])->assertNotFound();
        $this->putJson("/api/v1/operations/suppliers/$foreign", ['name' => 'Hijack'])->assertNotFound();
        $this->getJson("/api/v1/operations/suppliers/$foreign/product-costs?product=$p")->assertNotFound();
        $this->receive($foreign, $line)->assertNotFound();
        $this->order($foreign, $line)->assertNotFound();
        $this->getJson('/api/v1/operations/suppliers')->assertOk()->assertJsonPath('total', 1);
        $this->getJson("/api/v1/operations/purchase-orders/$foreignPo")->assertNotFound();
        $this->postJson("/api/v1/operations/purchase-orders/$foreignPo/place")->assertNotFound();
        $this->postJson("/api/v1/operations/purchase-orders/$foreignPo/cancel", ['reason' => 'Hijack attempt'])->assertNotFound();
        $this->receive($mine, $line, ['purchase_order' => $foreignPo])->assertNotFound();
        $this->getJson("/api/v1/operations/goods-receipts/$foreignGrn")->assertNotFound();
        $this->getJson('/api/v1/operations/goods-receipts')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/operations/purchase-orders')->assertOk()->assertJsonPath('total', 0);
        // A foreign branch cannot be used either.
        $this->receive($mine, $line, ['branch' => $otherBranch->public_id])->assertNotFound();
        $this->pay($mine, ['branch' => $otherBranch->public_id])->assertNotFound();
        $this->assertDatabaseCount('supplier_ledger', 0);
        $this->assertSame('ordered', DB::table('purchase_orders')->where('public_id', $foreignPo)->value('status'));
        $this->assertSame('300.00', bcadd((string) DB::table('suppliers')->where('id', $foreignId)->value('balance'), '0', 2));
    }

    public function test_ledger_and_receipt_rows_reject_update_and_delete(): void
    {
        $p = $this->product();
        $supplier = $this->supplier();
        $this->receive($supplier, [['product' => $p, 'quantity' => '1.000', 'unit_cost' => '60.0000']], ['payment' => ['method' => 'bank_transfer', 'amount' => '10.00', 'reference' => 'IBFT-1']])->assertCreated();
        foreach (['supplier_ledger' => ['note' => 'x'], 'goods_receipts' => ['note' => 'x'], 'goods_receipt_lines' => ['unit_cost' => '1.0000']] as $table => $change) {
            foreach (['update', 'delete'] as $operation) {
                try {
                    $operation === 'update' ? DB::table($table)->update($change) : DB::table($table)->delete();
                    $this->fail("$table $operation should be rejected.");
                } catch (QueryException $e) {
                    $this->assertStringContainsString('immutable', $e->getMessage());
                }
            }
        }
        $this->assertDatabaseCount('supplier_ledger', 2);
        $this->assertDatabaseCount('goods_receipt_lines', 1);
    }
}
