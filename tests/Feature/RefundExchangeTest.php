<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TenantService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** 2C-3: refund methods (cash / card / bank / wallet / khata, split) and exchanges. */
class RefundExchangeTest extends TestCase
{
    use RefreshDatabase;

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
        $this->tenant = app(TenantService::class)->create($this->owner, 'Refund Store');
        $this->branch = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->branchId = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('id');
        $this->warehouse = DB::table('warehouses')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->warehouseId = DB::table('warehouses')->where('tenant_id', $this->tenant->id)->value('id');
        $this->register = DB::table('registers')->where('tenant_id', $this->tenant->id)->value('public_id');
        DB::table('subscriptions')->where('tenant_id', $this->tenant->id)->update(['plan_id' => DB::table('plans')->where('key', 'standard')->value('id')]);
        DB::table('tenant_feature_overrides')->insert(['tenant_id' => $this->tenant->id, 'feature_id' => DB::table('features')->where('key', 'returns')->value('id'), 'enabled' => true]);
        $this->actingAs($this->owner, 'web')->withHeader('X-Tenant-ID', $this->tenant->public_id);
    }

    private function product(string $sku, string $price = '100.00', array $extra = [], ?array $serials = null): string
    {
        $p = $this->postJson('/api/v1/operations/products', array_replace(['name' => 'Item '.$sku, 'sku' => $sku, 'type' => 'standard', 'unit' => 'piece', 'cost_price' => '60.0000', 'selling_price' => $price, 'tax_rate' => '0.0000', 'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true, 'barcodes' => []], $extra))->assertCreated()->json('public_id');
        $body = ['branch' => $this->branch, 'warehouse' => $this->warehouse, 'product' => $p, 'quantity' => $serials ? (string) count($serials) : '10.000', 'unit_cost' => '60.0000', 'type' => 'opening_stock', 'reason' => 'Initial count', 'idempotency_key' => (string) Str::uuid()];
        if ($serials) {
            $body['serials'] = $serials;
        }
        $this->postJson('/api/v1/operations/inventory/adjustments', $body)->assertCreated();

        return $p;
    }

    private function shift(): string
    {
        return DB::table('register_shifts')->where('tenant_id', $this->tenant->id)->where('user_id', $this->owner->id)->whereNull('closed_at')->value('public_id')
            ?? $this->postJson('/api/v1/operations/shifts', ['branch' => $this->branch, 'register' => $this->register, 'opening_float' => '1000.00', 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('public_id');
    }

    private function sell(array $lines, array $payments, array $extra = []): array
    {
        return $this->postJson('/api/v1/operations/sales', array_replace(['idempotency_key' => (string) Str::uuid(), 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'shift' => $this->shift(), 'lines' => $lines, 'payments' => $payments], $extra))->assertCreated()->json();
    }

    private function refund(string $sale, array $lines, array $extra = [])
    {
        return $this->postJson("/api/v1/operations/sales/$sale/returns", array_replace(['idempotency_key' => (string) Str::uuid(), 'shift' => $this->shift(), 'reason' => 'Customer return', 'lines' => $lines], $extra));
    }

    private function exchange(string $sale, array $returnLines, array $newLines, array $settlement = [], array $extra = [])
    {
        $body = array_replace(['idempotency_key' => (string) Str::uuid(), 'branch' => $this->branch, 'shift' => $this->shift(), 'sale' => $sale, 'reason' => 'Exchange for another item', 'return_lines' => $returnLines,
            'new_sale' => ['warehouse' => $this->warehouse, 'lines' => $newLines]], $extra);
        if ($settlement) {
            $body['settlement'] = $settlement;
        }

        return $this->postJson('/api/v1/operations/exchanges', $body);
    }

    private function expected(): string
    {
        return $this->getJson('/api/v1/operations/bootstrap')->assertOk()->json('shift.expected_cash');
    }

    private function summary(): array
    {
        return $this->getJson('/api/v1/operations/reports/summary?branch='.$this->branch)->assertOk()->json();
    }

    private function stock(string $product): string
    {
        return bcadd((string) DB::table('stock_balances')->where('warehouse_id', $this->warehouseId)->where('product_id', DB::table('products')->where('public_id', $product)->value('id'))->value('quantity'), '0', 3);
    }

    private function customer(string $limit = '1000.00'): string
    {
        return $this->postJson('/api/v1/operations/customers', ['branch' => $this->branch, 'name' => 'Bilal Traders', 'phone' => '0300'.random_int(1000000, 9999999), 'price_tier' => 'retail', 'marketing_consent' => false, 'credit_limit' => $limit])->assertCreated()->json('public_id');
    }

    private function balance(string $customer): string
    {
        return bcadd((string) DB::table('customers')->where('public_id', $customer)->value('balance'), '0', 2);
    }

    private static function sumNet(array $summary): string
    {
        $sum = '0.00';
        foreach ($summary['payments_net'] as $value) {
            $sum = bcadd($sum, $value, 2);
        }

        return $sum;
    }

    public function test_card_refund_has_no_drawer_effect_and_comes_off_card_takings(): void
    {
        $p = $this->product('CARD');
        $sale = $this->sell([['product' => $p, 'quantity' => '2.000']], [['method' => 'external_card', 'amount' => '200.00', 'reference' => 'TERM-778']]);
        $this->assertSame('1000.00', $this->expected());
        $doc = $this->refund($sale['public_id'], [['product' => $p, 'quantity' => '1.000', 'restock' => true]], ['refunds' => [['method' => 'card', 'amount' => '100.00', 'reference' => '4242']]])
            ->assertCreated()->assertJsonPath('total', '100.00')->assertJsonPath('cash_amount', '0.00')->assertJsonPath('credit_amount', '0.00')
            ->assertJsonPath('refunds', [['method' => 'card', 'amount' => '100.00', 'reference' => '4242']])->assertJsonPath('exchange', null)->json();
        $this->assertSame('1000.00', $this->expected());
        $this->assertDatabaseHas('sale_return_refunds', ['return_id' => $doc['id'], 'method' => 'card', 'reference' => '4242']);
        $summary = $this->summary();
        $this->assertSame('100.00', $summary['payments_net']['external_card']);
        $this->assertSame('0.00', $summary['payments_net']['cash']);
        $this->assertSame('100.00', $summary['refunds_by_method']['card']);
        $this->assertSame($summary['net_receipts'], self::sumNet($summary));
        // Sale document lists the return and its refund rows.
        $this->getJson('/api/v1/operations/sales/'.$sale['public_id'])->assertOk()->assertJsonPath('returns.0.public_id', $doc['public_id'])->assertJsonPath('returns.0.refunds.0.method', 'card')->assertJsonPath('exchange', null);
        $this->postJson('/api/v1/operations/shifts/'.$this->shift().'/close', ['actual_cash' => '1000.00', 'idempotency_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('cash_difference', '0.00');
    }

    public function test_bank_and_wallet_refunds_need_a_reference_and_amounts_must_add_up(): void
    {
        $p = $this->product('BANK');
        $sale = $this->sell([['product' => $p, 'quantity' => '2.000']], [['method' => 'cash', 'amount' => '200.00']]);
        $line = [['product' => $p, 'quantity' => '1.000', 'restock' => true]];
        $this->refund($sale['public_id'], $line, ['refunds' => [['method' => 'bank_transfer', 'amount' => '100.00']]])->assertUnprocessable()->assertJsonValidationErrors('refunds.0.reference');
        $this->refund($sale['public_id'], $line, ['refunds' => [['method' => 'wallet', 'amount' => '100.00', 'reference' => 'ab']]])->assertUnprocessable()->assertJsonValidationErrors('refunds.0.reference');
        $this->refund($sale['public_id'], $line, ['refunds' => [['method' => 'card', 'amount' => '100.00', 'reference' => ' ']]])->assertUnprocessable()->assertJsonValidationErrors('refunds.0.reference');
        $this->refund($sale['public_id'], $line, ['refunds' => [['method' => 'cash', 'amount' => '90.00']]])->assertUnprocessable()->assertJsonValidationErrors('refunds');
        $this->refund($sale['public_id'], $line, ['refunds' => [['method' => 'exchange', 'amount' => '100.00']]])->assertUnprocessable()->assertJsonValidationErrors('refunds.0.method');
        $this->refund($sale['public_id'], $line, ['refunds' => [['method' => 'cash', 'amount' => '0.00'], ['method' => 'cash', 'amount' => '100.00']]])->assertUnprocessable();
        $this->assertDatabaseCount('sale_returns', 0);
        $this->assertDatabaseCount('inventory_movements', 2);
        $this->refund($sale['public_id'], $line, ['refunds' => [['method' => 'bank_transfer', 'amount' => '100.00', 'reference' => 'IBFT-99812']]])->assertCreated()->assertJsonPath('refunds.0.reference', 'IBFT-99812')->assertJsonPath('cash_amount', '0.00');
        $this->assertSame('1200.00', $this->expected());
    }

    public function test_split_refund_only_takes_the_cash_part_from_the_drawer(): void
    {
        $p = $this->product('SPLIT');
        $sale = $this->sell([['product' => $p, 'quantity' => '2.000']], [['method' => 'cash', 'amount' => '200.00']]);
        $this->assertSame('1200.00', $this->expected());
        $this->refund($sale['public_id'], [['product' => $p, 'quantity' => '2.000', 'restock' => true]], ['refunds' => [['method' => 'cash', 'amount' => '120.00'], ['method' => 'wallet', 'amount' => '80.00', 'reference' => 'JazzCash 0300-1234567']]])
            ->assertCreated()->assertJsonPath('cash_amount', '120.00')->assertJsonPath('refunds.1.method', 'wallet')->assertJsonPath('refunds.1.amount', '80.00');
        $this->assertSame('1080.00', $this->expected());
        $summary = $this->summary();
        $this->assertSame('80.00', $summary['payments_net']['cash']);
        $this->assertSame('-80.00', $summary['payments_net']['wallet']);
        $this->assertSame('0.00', $summary['net_receipts']);
        $this->assertSame($summary['net_receipts'], self::sumNet($summary));
    }

    public function test_default_mix_follows_the_original_tenders_and_caps_each_method(): void
    {
        $p = $this->product('MIX');
        // 400.00: card 300 + cash 150 (50 change) -> cash received net 100.
        $sale = $this->sell([['product' => $p, 'quantity' => '4.000']], [['method' => 'external_card', 'amount' => '300.00', 'reference' => 'TERM-1'], ['method' => 'cash', 'amount' => '150.00']]);
        $preview = $this->postJson('/api/v1/operations/sales/'.$sale['public_id'].'/returns/preview', ['lines' => [['product' => $p, 'quantity' => '2.000']]])->assertOk()
            ->assertJsonPath('total', '200.00')->assertJsonPath('refundable.card', '300.00')->assertJsonPath('refundable.cash', '100.00')->json();
        $this->assertSame([['method' => 'cash', 'amount' => '50.00', 'reference' => null], ['method' => 'card', 'amount' => '150.00', 'reference' => 'TERM-1']], $preview['refunds']);
        $this->assertDatabaseCount('sale_returns', 0);
        // An explicit card refund first uses up 200 of the card's 300.
        $this->refund($sale['public_id'], [['product' => $p, 'quantity' => '2.000', 'restock' => true]], ['refunds' => [['method' => 'card', 'amount' => '200.00', 'reference' => 'TERM-1']]])->assertCreated();
        // Default for the remaining 200: card share 150 capped at 100, cash 50 + the leftover 50.
        $doc = $this->refund($sale['public_id'], [['product' => $p, 'quantity' => '2.000', 'restock' => true]])->assertCreated()->json();
        $this->assertSame([['method' => 'cash', 'amount' => '100.00', 'reference' => null], ['method' => 'card', 'amount' => '100.00', 'reference' => 'TERM-1']], $doc['refunds']);
        $this->assertSame('100.00', $doc['cash_amount']);
        $this->assertSame('1000.00', $this->expected());
        $summary = $this->summary();
        $this->assertSame(['0.00', '0.00'], [$summary['payments_net']['cash'], $summary['payments_net']['external_card']]);
    }

    public function test_old_cash_and_credit_returns_are_unchanged_and_legacy_rows_still_reconcile(): void
    {
        $p = $this->product('OLD');
        $customer = $this->customer();
        $sale = $this->sell([['product' => $p, 'quantity' => '2.000']], [['method' => 'cash', 'amount' => '50.00'], ['method' => 'credit', 'amount' => '150.00']], ['customer' => $customer]);
        $this->refund($sale['public_id'], [['product' => $p, 'quantity' => '1.000', 'restock' => true]])->assertCreated()->assertJsonPath('credit_amount', '100.00')->assertJsonPath('cash_amount', '0.00')
            ->assertJsonPath('refunds', [['method' => 'credit', 'amount' => '100.00', 'reference' => null]]);
        $this->refund($sale['public_id'], [['product' => $p, 'quantity' => '1.000', 'restock' => true]])->assertCreated()->assertJsonPath('credit_amount', '50.00')->assertJsonPath('cash_amount', '50.00');
        $this->assertSame('0.00', $this->balance($customer));
        $this->assertSame('1000.00', $this->expected());

        // A return recorded before refund methods existed (no refund rows): cash = total - credit.
        $legacy = $this->sell([['product' => $p, 'quantity' => '2.000']], [['method' => 'cash', 'amount' => '200.00']]);
        $uuid = (string) Str::uuid();
        DB::table('sale_returns')->insert(['public_id' => $uuid, 'tenant_id' => $this->tenant->id, 'branch_id' => $this->branchId, 'sale_id' => $legacy['id'], 'warehouse_id' => $this->warehouseId, 'shift_id' => DB::table('register_shifts')->where('public_id', $this->shift())->value('id'), 'user_id' => $this->owner->id, 'payload_hash' => str_repeat('a', 64), 'receipt_number' => 'CR-LEGACY', 'total' => '100.00', 'tax_total' => '0.00', 'cost_reversed' => '0.0000', 'credit_amount' => '0.00', 'reason' => 'Legacy', 'created_at' => now()]);
        $this->assertSame('1100.00', $this->expected());
        $this->getJson("/api/v1/operations/returns/$uuid")->assertOk()->assertJsonPath('cash_amount', '100.00')->assertJsonPath('refunds', [['method' => 'cash', 'amount' => '100.00', 'reference' => null]]);
        $summary = $this->summary();
        $this->assertSame('150.00', $summary['refunds_by_method']['cash']);
        $this->assertSame('150.00', $summary['refunds_by_method']['credit']);
        $this->assertSame($summary['net_receipts'], self::sumNet($summary));
        // The default mix of the legacy sale knows 100 cash already went back.
        $this->postJson('/api/v1/operations/sales/'.$legacy['public_id'].'/returns/preview', ['lines' => [['product' => $p, 'quantity' => '1.000']]])->assertOk()->assertJsonPath('refundable.cash', '100.00');
    }

    public function test_khata_refund_needs_a_customer_and_can_become_store_credit(): void
    {
        $p = $this->product('KHATA');
        $sale = $this->sell([['product' => $p, 'quantity' => '2.000']], [['method' => 'cash', 'amount' => '200.00']]);
        $line = [['product' => $p, 'quantity' => '1.000', 'restock' => true]];
        $this->refund($sale['public_id'], $line, ['refunds' => [['method' => 'credit', 'amount' => '100.00']]])->assertUnprocessable()->assertJsonValidationErrors('refunds');
        $customer = $this->customer('0.00');
        $this->refund($sale['public_id'], $line, ['customer' => $customer, 'refunds' => [['method' => 'credit', 'amount' => '60.00'], ['method' => 'cash', 'amount' => '40.00']]])
            ->assertCreated()->assertJsonPath('credit_amount', '60.00')->assertJsonPath('cash_amount', '40.00');
        // Store credit: the business now owes the walk-in customer 60.00.
        $this->assertSame('-60.00', $this->balance($customer));
        $this->assertSame('1160.00', $this->expected());
        // The store credit pays for a later credit sale even with no credit limit.
        $this->sell([['product' => $p, 'quantity' => '1.000']], [['method' => 'credit', 'amount' => '50.00'], ['method' => 'cash', 'amount' => '50.00']], ['customer' => $customer]);
        $this->assertSame('-10.00', $this->balance($customer));
        // Beyond the store credit the normal credit rules apply (no limit set -> no khata).
        $this->postJson('/api/v1/operations/sales', ['idempotency_key' => (string) Str::uuid(), 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'shift' => $this->shift(), 'customer' => $customer, 'lines' => [['product' => $p, 'quantity' => '1.000']], 'payments' => [['method' => 'credit', 'amount' => '100.00']]])->assertUnprocessable();
        $this->assertSame('-10.00', $this->balance($customer));
    }

    public function test_exchange_with_difference_to_pay(): void
    {
        $a = $this->product('A', '100.00');
        $b = $this->product('B', '150.00');
        $sale = $this->sell([['product' => $a, 'quantity' => '1.000']], [['method' => 'cash', 'amount' => '100.00']]);
        $this->exchange($sale['public_id'], [['product' => $a, 'quantity' => '1.000']], [['product' => $b, 'quantity' => '1.000']])->assertUnprocessable()->assertJsonValidationErrors('settlement.payments');
        $this->exchange($sale['public_id'], [['product' => $a, 'quantity' => '1.000']], [['product' => $b, 'quantity' => '1.000']], ['payments' => [['method' => 'cash', 'amount' => '100.00']], 'refunds' => [['method' => 'cash', 'amount' => '1.00']]])->assertUnprocessable()->assertJsonValidationErrors('settlement.refunds');
        $this->assertDatabaseCount('sale_returns', 0);
        $this->assertSame(1, DB::table('sales')->count());

        $res = $this->exchange($sale['public_id'], [['product' => $a, 'quantity' => '1.000']], [['product' => $b, 'quantity' => '1.000', 'expected_unit_price' => '150.00']], ['payments' => [['method' => 'cash', 'amount' => '100.00']]])
            ->assertCreated()->assertJsonPath('exchange.return_value', '100.00')->assertJsonPath('exchange.new_total', '150.00')->assertJsonPath('exchange.net', '50.00')->assertJsonPath('exchange.direction', 'pay')
            ->assertJsonPath('return.refunds', [['method' => 'exchange', 'amount' => '100.00', 'reference' => null]])->assertJsonPath('return.cash_amount', '0.00')
            ->assertJsonPath('sale.total', '150.00')->assertJsonPath('sale.change_due', '50.00')->assertJsonPath('sale.payments.0.method', 'exchange_credit')->assertJsonPath('sale.payments.0.amount', '100.00')
            ->assertJsonPath('sale.exchange.return.lines.0.name', 'Item A')->assertJsonPath('sale.exchange.direction', 'pay')->json();
        $this->assertSame($res['exchange']['public_id'], $res['return']['exchange']['public_id']);
        $this->assertSame($res['sale']['public_id'], $res['return']['exchange']['sale']['public_id']);
        $this->assertSame('10.000', $this->stock($a));
        $this->assertSame('9.000', $this->stock($b));
        // 1000 float + 100 original sale + 100 cash tendered - 50 change.
        $this->assertSame('1150.00', $this->expected());
        $summary = $this->summary();
        $this->assertSame(2, $summary['sales_count']);
        $this->assertSame('250.00', $summary['gross_receipts']);
        $this->assertSame('100.00', $summary['cash_refunds']);
        $this->assertSame('150.00', $summary['net_receipts']);
        $this->assertSame('150.00', $summary['payments_net']['cash']);
        $this->assertArrayNotHasKey('exchange_credit', $summary['payments_net']);
        $this->assertSame('100.00', $summary['exchange_credit']);
        $this->assertSame('100.00', $summary['refunds_by_method']['exchange']);
        $this->assertSame(1, $summary['exchanges_count']);
        $this->assertSame($summary['net_receipts'], self::sumNet($summary));
        // Reprints.
        $this->getJson('/api/v1/operations/exchanges/'.$res['exchange']['public_id'])->assertOk()->assertJsonPath('exchange.direction', 'pay')->assertJsonPath('sale.public_id', $res['sale']['public_id']);
        $this->getJson('/api/v1/operations/sales/'.$sale['public_id'])->assertOk()->assertJsonPath('returns.0.exchange', $res['exchange']['public_id'])->assertJsonPath('lines.0.returned_quantity', '1.000');
        $this->postJson('/api/v1/operations/shifts/'.$this->shift().'/close', ['actual_cash' => '1150.00', 'idempotency_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('cash_difference', '0.00');
    }

    public function test_exchange_with_difference_to_refund(): void
    {
        $a = $this->product('A', '100.00');
        $b = $this->product('B', '150.00');
        $sale = $this->sell([['product' => $a, 'quantity' => '2.000']], [['method' => 'external_card', 'amount' => '200.00', 'reference' => 'TERM-9']]);
        $this->exchange($sale['public_id'], [['product' => $a, 'quantity' => '2.000']], [['product' => $b, 'quantity' => '1.000']], ['refunds' => [['method' => 'cash', 'amount' => '40.00']]])->assertUnprocessable()->assertJsonValidationErrors('settlement.refunds');
        $this->exchange($sale['public_id'], [['product' => $a, 'quantity' => '2.000']], [['product' => $b, 'quantity' => '1.000']], ['payments' => [['method' => 'cash', 'amount' => '10.00']]])->assertUnprocessable()->assertJsonValidationErrors('settlement.payments');
        $res = $this->exchange($sale['public_id'], [['product' => $a, 'quantity' => '2.000']], [['product' => $b, 'quantity' => '1.000']], ['refunds' => [['method' => 'cash', 'amount' => '50.00']]])
            ->assertCreated()->assertJsonPath('exchange.direction', 'refund')->assertJsonPath('exchange.net', '50.00')
            ->assertJsonPath('return.refunds', [['method' => 'exchange', 'amount' => '150.00', 'reference' => null], ['method' => 'cash', 'amount' => '50.00', 'reference' => null]])
            ->assertJsonPath('sale.payments.0.method', 'exchange_credit')->assertJsonPath('sale.payments.0.amount', '150.00')->assertJsonPath('sale.change_due', '0.00')->json();
        $this->assertCount(1, $res['sale']['payments']);
        $this->assertSame('950.00', $this->expected());
        $summary = $this->summary();
        $this->assertSame('-50.00', $summary['payments_net']['cash']);
        $this->assertSame('200.00', $summary['payments_net']['external_card']);
        $this->assertSame('150.00', $summary['net_receipts']);
        $this->assertSame($summary['net_receipts'], self::sumNet($summary));

        // Without settlement refunds the difference follows the default mix (back to the card).
        $sale2 = $this->sell([['product' => $a, 'quantity' => '2.000']], [['method' => 'external_card', 'amount' => '200.00', 'reference' => 'TERM-10']]);
        $this->exchange($sale2['public_id'], [['product' => $a, 'quantity' => '2.000']], [['product' => $b, 'quantity' => '1.000']])->assertCreated()
            ->assertJsonPath('return.refunds', [['method' => 'exchange', 'amount' => '150.00', 'reference' => null], ['method' => 'card', 'amount' => '50.00', 'reference' => 'TERM-10']]);
        $this->assertSame('950.00', $this->expected());
    }

    public function test_even_exchange_needs_no_settlement(): void
    {
        $a = $this->product('A', '100.00');
        $c = $this->product('C', '100.00');
        $sale = $this->sell([['product' => $a, 'quantity' => '1.000']], [['method' => 'cash', 'amount' => '100.00']]);
        $this->exchange($sale['public_id'], [['product' => $a, 'quantity' => '1.000', 'restock' => false]], [['product' => $c, 'quantity' => '1.000']])->assertCreated()
            ->assertJsonPath('exchange.direction', 'even')->assertJsonPath('exchange.net', '0.00')->assertJsonPath('return.lines.0.total', '100.00')->assertJsonPath('return.lines.0.quantity', '1.000');
        $this->assertSame('9.000', $this->stock($a));
        $this->assertSame('9.000', $this->stock($c));
        $this->assertSame('1100.00', $this->expected());
        // Nothing left to return on the original sale.
        $this->exchange($sale['public_id'], [['product' => $a, 'quantity' => '1.000']], [['product' => $c, 'quantity' => '1.000']])->assertUnprocessable()->assertJsonValidationErrors('return_lines');
    }

    public function test_exchange_of_a_khata_sale_keeps_the_customer_and_refunds_the_khata_first(): void
    {
        $a = $this->product('A', '100.00');
        $b = $this->product('B', '150.00');
        $d = $this->product('D', '300.00');
        $customer = $this->customer();
        $sale = $this->sell([['product' => $a, 'quantity' => '2.000']], [['method' => 'credit', 'amount' => '200.00']], ['customer' => $customer]);
        $this->assertSame('200.00', $this->balance($customer));
        // Cheaper item: the 50 difference comes off the khata (default mix), the customer stays.
        $this->exchange($sale['public_id'], [['product' => $a, 'quantity' => '2.000']], [['product' => $b, 'quantity' => '1.000']])->assertCreated()
            ->assertJsonPath('sale.customer.public_id', $customer)->assertJsonPath('return.credit_amount', '50.00')
            ->assertJsonPath('return.refunds', [['method' => 'exchange', 'amount' => '150.00', 'reference' => null], ['method' => 'credit', 'amount' => '50.00', 'reference' => null]]);
        $this->assertSame('150.00', $this->balance($customer));
        $this->assertSame('1000.00', $this->expected());
        // Dearer item paid partly on khata: exchange credit 150 + khata 150.
        $sale2 = DB::table('sales')->where('tenant_id', $this->tenant->id)->orderByDesc('id')->value('public_id');
        $this->exchange($sale2, [['product' => $b, 'quantity' => '1.000']], [['product' => $d, 'quantity' => '1.000']], ['payments' => [['method' => 'credit', 'amount' => '150.00']]])->assertCreated()
            ->assertJsonPath('exchange.direction', 'pay')->assertJsonPath('sale.customer.balance_after', '300.00')->assertJsonPath('sale.payments.1.method', 'credit');
        $this->assertSame('300.00', $this->balance($customer));
        $summary = $this->summary();
        $this->assertSame($summary['net_receipts'], self::sumNet($summary));
        $this->assertSame('300.00', $summary['net_receipts']);

        // Walk-in sale exchanged for something cheaper: the difference becomes store credit of the chosen customer.
        $walkIn = $this->sell([['product' => $b, 'quantity' => '1.000']], [['method' => 'cash', 'amount' => '150.00']]);
        $other = $this->customer('0.00');
        $this->exchange($walkIn['public_id'], [['product' => $b, 'quantity' => '1.000']], [['product' => $a, 'quantity' => '1.000']], ['refunds' => [['method' => 'credit', 'amount' => '50.00']]])->assertUnprocessable()->assertJsonValidationErrors('settlement.refunds');
        $this->exchange($walkIn['public_id'], [['product' => $b, 'quantity' => '1.000']], [['product' => $a, 'quantity' => '1.000']], ['refunds' => [['method' => 'credit', 'amount' => '50.00']]], ['new_sale' => ['warehouse' => $this->warehouse, 'customer' => $other, 'lines' => [['product' => $a, 'quantity' => '1.000']]]])->assertCreated();
        $this->assertSame('-50.00', $this->balance($other));
    }

    public function test_exchange_of_serial_numbered_items_on_both_sides(): void
    {
        $imei = fn (string $base14) => $base14.(function ($b) {
            $sum = 0;
            for ($i = 0; $i < 14; $i++) {
                $d = (int) $b[13 - $i];
                if ($i % 2 === 0) {
                    $d *= 2;
                    $d = $d > 9 ? $d - 9 : $d;
                }
                $sum += $d;
            }

            return (10 - $sum % 10) % 10;
        })($base14);
        [$x, $y, $z] = [$imei('35000000000071'), $imei('35000000000072'), $imei('35000000000073')];
        $phone = $this->product('PH', '50000.00', ['serial_tracking' => 'imei', 'warranty_months' => 12], [$x, $y, $z]);
        $sale = $this->sell([['product' => $phone, 'quantity' => '1', 'serials' => [$x]]], [['method' => 'cash', 'amount' => '50000.00']]);
        // The returned unit must be named; the new unit must be in stock.
        $this->exchange($sale['public_id'], [['product' => $phone, 'quantity' => '1']], [['product' => $phone, 'quantity' => '1', 'serials' => [$y]]])->assertUnprocessable()->assertJsonValidationErrors('return_lines.0.serials');
        $this->exchange($sale['public_id'], [['product' => $phone, 'quantity' => '1', 'serials' => [$x]]], [['product' => $phone, 'quantity' => '1', 'serials' => [$x]]])->assertCreated()
            ->assertJsonPath('exchange.direction', 'even');
        // Swapping a unit for itself works: the return puts it back in stock before the new sale takes it.
        $this->assertSame('sold', DB::table('product_serials')->where('serial', $x)->value('status'));
        $sale2 = $this->sell([['product' => $phone, 'quantity' => '1', 'serials' => [$y]]], [['method' => 'cash', 'amount' => '50000.00']]);
        // The new side fails after the return was written: everything rolls back together.
        $returns = DB::table('sale_returns')->count();
        $this->exchange($sale2['public_id'], [['product' => $phone, 'quantity' => '1', 'serials' => [$y]]], [['product' => $phone, 'quantity' => '1', 'serials' => [$x]]])->assertUnprocessable()->assertJsonValidationErrors('new_sale.lines.0.serials');
        $this->assertSame($returns, DB::table('sale_returns')->count());
        $this->assertSame('sold', DB::table('product_serials')->where('serial', $y)->value('status'));
        $res = $this->exchange($sale2['public_id'], [['product' => $phone, 'quantity' => '1', 'serials' => [$y]]], [['product' => $phone, 'quantity' => '1', 'serials' => [$z]]])->assertCreated()
            ->assertJsonPath('return.lines.0.serials', [$y])->assertJsonPath('sale.lines.0.serials', [$z])->assertJsonPath('sale.exchange.return.lines.0.serials', [$y])->json();
        $this->assertSame('in_stock', DB::table('product_serials')->where('serial', $y)->value('status'));
        $this->assertSame([$res['sale']['id'], 'sold'], [(int) DB::table('product_serials')->where('serial', $z)->value('sale_id'), DB::table('product_serials')->where('serial', $z)->value('status')]);
        $this->assertSame('1.000', $this->stock($phone));
        $this->assertSame(1, DB::table('product_serials')->where('status', 'in_stock')->count());
    }

    public function test_exchange_is_idempotent_and_conflicting_reuse_is_409(): void
    {
        $a = $this->product('A', '100.00');
        $b = $this->product('B', '150.00');
        $sale = $this->sell([['product' => $a, 'quantity' => '2.000']], [['method' => 'cash', 'amount' => '200.00']]);
        $key = (string) Str::uuid();
        $first = $this->exchange($sale['public_id'], [['product' => $a, 'quantity' => '1.000']], [['product' => $b, 'quantity' => '1.000']], ['payments' => [['method' => 'cash', 'amount' => '50.00']]], ['idempotency_key' => $key])->assertCreated()->json();
        $again = $this->exchange($sale['public_id'], [['product' => $a, 'quantity' => '1.000']], [['product' => $b, 'quantity' => '1.000']], ['payments' => [['method' => 'cash', 'amount' => '50.00']]], ['idempotency_key' => $key])->assertCreated()->json();
        $this->assertSame($first['exchange']['public_id'], $again['exchange']['public_id']);
        $this->assertSame($first['sale']['public_id'], $again['sale']['public_id']);
        $this->assertSame($first['return']['public_id'], $again['return']['public_id']);
        $this->assertDatabaseCount('exchanges', 1);
        $this->assertDatabaseCount('sale_returns', 1);
        $this->assertSame(2, DB::table('sales')->count());
        $this->exchange($sale['public_id'], [['product' => $a, 'quantity' => '1.000']], [['product' => $b, 'quantity' => '1.000']], ['payments' => [['method' => 'cash', 'amount' => '60.00']]], ['idempotency_key' => $key])->assertConflict();
        $this->assertSame('1250.00', $this->expected());
        $this->expectException(QueryException::class);
        DB::table('exchanges')->delete();
    }

    public function test_refund_rows_are_append_only(): void
    {
        $p = $this->product('IMM');
        $sale = $this->sell([['product' => $p, 'quantity' => '1.000']], [['method' => 'cash', 'amount' => '100.00']]);
        $this->refund($sale['public_id'], [['product' => $p, 'quantity' => '1.000', 'restock' => true]])->assertCreated();
        $this->expectException(QueryException::class);
        DB::table('sale_return_refunds')->update(['amount' => '1.00']);
    }

    public function test_exchange_needs_refund_permission_and_the_sale_branch(): void
    {
        $a = $this->product('A', '100.00');
        $sale = $this->sell([['product' => $a, 'quantity' => '1.000']], [['method' => 'cash', 'amount' => '100.00']]);
        $staff = User::factory()->create();
        DB::table('tenant_users')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $staff->id]);
        $role = DB::table('roles')->insertGetId(['tenant_id' => $this->tenant->id, 'public_id' => (string) Str::uuid(), 'name' => 'Seller only', 'created_at' => now(), 'updated_at' => now()]);
        foreach (DB::table('permissions')->whereIn('key', ['sales.create', 'sales.view'])->pluck('id') as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        }
        DB::table('user_role_assignments')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $staff->id, 'role_id' => $role, 'branch_id' => $this->branchId]);
        $register = (string) Str::uuid();
        DB::table('registers')->insert(['public_id' => $register, 'tenant_id' => $this->tenant->id, 'branch_id' => $this->branchId, 'name' => 'Counter 2', 'active' => true]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($staff, 'web');
        $shift = $this->postJson('/api/v1/operations/shifts', ['branch' => $this->branch, 'register' => $register, 'opening_float' => '0.00', 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('public_id');
        $this->exchange($sale['public_id'], [['product' => $a, 'quantity' => '1.000']], [['product' => $a, 'quantity' => '1.000']], [], ['shift' => $shift])->assertForbidden();
        $this->postJson('/api/v1/operations/sales/'.$sale['public_id'].'/returns/preview', ['lines' => [['product' => $a, 'quantity' => '1.000']]])->assertForbidden();
        $this->assertDatabaseCount('exchanges', 0);
    }
}
