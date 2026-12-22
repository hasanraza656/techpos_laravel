<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TenantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReceiptSettingsTest extends TestCase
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
        $this->owner = User::factory()->create(['name' => 'Mubeen Cashier']);
        $this->tenant = app(TenantService::class)->create($this->owner, 'Mubeen Store');
        $this->branch = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->branchId = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('id');
        $this->warehouse = DB::table('warehouses')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->register = DB::table('registers')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->actingAs($this->owner, 'web')->withHeader('X-Tenant-ID', $this->tenant->public_id);
    }

    private function settings(array $overrides = []): array
    {
        return array_replace(['show_logo' => true, 'display_name' => 'Mubeen Electronics', 'address' => 'Shop 4, Main Bazar, Lahore', 'phone' => '0300-1234567', 'email' => 'shop@example.test',
            'show_tax_number' => true, 'header_note' => null, 'policy' => 'Exchange within 7 days with receipt.', 'footer_message' => 'Thank you!', 'show_customer' => true, 'default_paper' => '80', 'language' => 'en'], $overrides);
    }

    private function save(array $overrides = [])
    {
        return $this->putJson('/api/v1/settings/receipt', $this->settings($overrides));
    }

    private function product(): string
    {
        $p = $this->postJson('/api/v1/operations/products', ['name' => 'Charger', 'sku' => 'CHG1', 'type' => 'standard', 'unit' => 'piece', 'cost_price' => '60.0000', 'selling_price' => '100.00', 'tax_rate' => '0.0000', 'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true, 'barcodes' => []])->assertCreated()->json('public_id');
        $this->postJson('/api/v1/operations/inventory/adjustments', ['branch' => $this->branch, 'warehouse' => $this->warehouse, 'product' => $p, 'quantity' => '50.000', 'unit_cost' => '60.0000', 'type' => 'opening_stock', 'reason' => 'Initial count', 'idempotency_key' => (string) Str::uuid()])->assertCreated();

        return $p;
    }

    private function shift(): string
    {
        return $this->postJson('/api/v1/operations/shifts', ['branch' => $this->branch, 'register' => $this->register, 'opening_float' => '1000.00', 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('public_id');
    }

    private function sale(string $product, string $shift, array $extra = []): array
    {
        return array_replace(['idempotency_key' => (string) Str::uuid(), 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'shift' => $shift, 'lines' => [['product' => $product, 'quantity' => '2.000', 'expected_unit_price' => '100.00']], 'payments' => [['method' => 'cash', 'amount' => '200.00']]], $extra);
    }

    private function cashier(): User
    {
        $user = User::factory()->create();
        DB::table('tenant_users')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id]);
        $role = DB::table('roles')->where('tenant_id', $this->tenant->id)->where('name', 'Cashier')->value('id');
        DB::table('user_role_assignments')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'role_id' => $role, 'branch_id' => $this->branchId]);

        return $user;
    }

    private function actAs(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web');
    }

    private function onboarding(array $data): void
    {
        DB::table('onboarding_progress')->where('tenant_id', $this->tenant->id)->update(['data' => json_encode($data)]);
    }

    public function test_defaults_come_from_onboarding_until_first_save(): void
    {
        $this->onboarding(['address' => ' Shop 4, Main Bazar ', 'city' => 'Lahore', 'phone' => '0300-1112223']);
        $this->getJson('/api/v1/settings/receipt')->assertOk()->assertExactJson(['source' => 'defaults', 'receipt' => [
            'show_logo' => true, 'display_name' => null, 'address' => 'Shop 4, Main Bazar, Lahore', 'phone' => '0300-1112223', 'email' => null,
            'show_tax_number' => true, 'header_note' => null, 'policy' => null, 'footer_message' => 'Thank you for shopping with us!',
            'show_customer' => true, 'default_paper' => '80', 'language' => 'en', 'updated_at' => null,
        ]]);
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('receipt.display_name', 'Mubeen Store')
            ->assertJsonPath('receipt.address', 'Shop 4, Main Bazar, Lahore')->assertJsonPath('receipt.footer_message', 'Thank you for shopping with us!');
        // City alone still forms an address; nothing at all gives null.
        $this->onboarding(['city' => 'Karachi']);
        $this->getJson('/api/v1/settings/receipt')->assertOk()->assertJsonPath('receipt.address', 'Karachi')->assertJsonPath('receipt.phone', null);
        $this->onboarding([]);
        $this->getJson('/api/v1/settings/receipt')->assertOk()->assertJsonPath('receipt.address', null);
        // Once saved, onboarding answers no longer leak in, even for cleared fields.
        $this->onboarding(['address' => 'Old address', 'phone' => '0300']);
        $this->save(['address' => null, 'phone' => ''])->assertOk();
        $this->getJson('/api/v1/settings/receipt')->assertOk()->assertJsonPath('source', 'saved')->assertJsonPath('receipt.address', null)->assertJsonPath('receipt.phone', null);
    }

    public function test_put_validates_normalizes_audits_and_round_trips(): void
    {
        $this->putJson('/api/v1/settings/receipt', ['show_logo' => true])->assertUnprocessable()->assertJsonValidationErrors(['display_name', 'address', 'phone', 'email', 'show_tax_number', 'header_note', 'policy', 'footer_message', 'show_customer', 'default_paper', 'language']);
        $this->save(['email' => 'not-an-email', 'default_paper' => '72', 'display_name' => str_repeat('a', 81), 'policy' => str_repeat('p', 601), 'footer_message' => str_repeat('f', 301), 'header_note' => str_repeat('h', 201), 'phone' => str_repeat('1', 41), 'address' => str_repeat('x', 256), 'show_logo' => 'maybe'])
            ->assertUnprocessable()->assertJsonValidationErrors(['email', 'default_paper', 'display_name', 'policy', 'footer_message', 'header_note', 'phone', 'address', 'show_logo']);
        $this->assertArrayNotHasKey('receipt', $this->tenant->fresh()->settings ?? []);

        $urdu = 'شکریہ! دوبارہ تشریف لائیں';
        $res = $this->save(['display_name' => '  ', 'header_note' => '', 'footer_message' => $urdu, 'policy' => "Line one\r\nLine two\x07", 'default_paper' => 'a4', 'show_logo' => '0', 'show_customer' => 0])->assertOk()
            ->assertJsonPath('source', 'saved')->assertJsonPath('receipt.display_name', null)->assertJsonPath('receipt.header_note', null)
            ->assertJsonPath('receipt.footer_message', $urdu)->assertJsonPath('receipt.policy', "Line one\nLine two")->assertJsonPath('receipt.default_paper', 'a4')
            ->assertJsonPath('receipt.show_logo', false)->assertJsonPath('receipt.show_customer', false);
        $this->assertNotNull($res->json('receipt.updated_at'));
        $this->assertSame($res->json(), $this->getJson('/api/v1/settings/receipt')->assertOk()->json());
        $stored = $this->tenant->fresh()->settings;
        $this->assertSame($urdu, $stored['receipt']['footer_message']);
        $this->assertFalse($stored['receipt']['show_logo']);
        $audit = DB::table('audit_logs')->where('tenant_id', $this->tenant->id)->where('action', 'settings.receipt_updated')->first();
        $this->assertNotNull($audit);
        $this->assertContains('footer_message', json_decode($audit->metadata, true)['fields']);
        // Integer paper widths from JSON clients are accepted and stored as strings.
        $this->save(['default_paper' => 58])->assertOk()->assertJsonPath('receipt.default_paper', '58');
        // Other settings keys are preserved.
        $this->putJson('/api/v1/settings/tax', ['name' => 'GST', 'default_rate' => '17', 'tax_inclusive' => false, 'registration_number' => '1234567-8'])->assertOk();
        $this->save()->assertOk();
        $this->assertSame('GST', $this->tenant->fresh()->settings['tax_profile']['name']);
    }

    public function test_settings_need_settings_manage_and_saving_needs_a_verified_email(): void
    {
        $cashier = $this->cashier();
        $this->actAs($cashier);
        $this->getJson('/api/v1/settings/receipt')->assertForbidden();
        $this->save()->assertForbidden();
        // Read-only branding still reaches the cashier through bootstrap.
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('receipt.display_name', 'Mubeen Store');

        $unverified = User::factory()->unverified()->create();
        $tenant = app(TenantService::class)->create($unverified, 'Unverified Store');
        $this->actAs($unverified);
        $this->withHeader('X-Tenant-ID', $tenant->public_id);
        $this->getJson('/api/v1/settings/receipt')->assertOk()->assertJsonPath('source', 'defaults');
        $this->save()->assertForbidden();
        $this->assertArrayNotHasKey('receipt', $tenant->fresh()->settings ?? []);
    }

    public function test_bootstrap_exposes_resolved_header_logo_paper_and_branch_addresses(): void
    {
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('receipt.logo', null)->assertJsonPath('logo', null)
            ->assertJsonPath('default_paper', '80')->assertJsonPath('receipt.default_paper', '80')->assertJsonPath('branches.0.address', null);
        $logo = (string) Str::uuid();
        DB::table('tenant_media')->insert(['public_id' => $logo, 'tenant_id' => $this->tenant->id, 'slot' => 'logo', 'kind' => 'logo', 'path' => 'private/x.webp', 'mime' => 'image/webp', 'bytes' => 10, 'width' => 300, 'height' => 120, 'sha256' => str_repeat('0', 64), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('branches')->where('id', $this->branchId)->update(['address' => '  Plot 9, Liberty Market  ']);
        $this->save(['default_paper' => '58', 'header_note' => 'Open 10am–10pm'])->assertOk();
        $boot = $this->getJson('/api/v1/operations/bootstrap')->assertOk();
        $this->assertSame(['display_name' => 'Mubeen Electronics', 'address' => 'Shop 4, Main Bazar, Lahore', 'phone' => '0300-1234567', 'email' => 'shop@example.test',
            'tax_label' => 'Tax No', 'tax_number' => null, 'header_note' => 'Open 10am–10pm', 'policy' => 'Exchange within 7 days with receipt.', 'footer_message' => 'Thank you!',
            'show_logo' => true, 'show_customer' => true, 'language' => 'en', 'logo' => ['public_id' => $logo, 'url' => '/api/v1/media/'.$logo, 'width' => 300, 'height' => 120], 'default_paper' => '58'], $boot->json('receipt'));
        $this->assertSame($logo, $boot->json('logo.public_id'));
        $this->assertSame('58', $boot->json('default_paper'));
        $this->assertSame('Plot 9, Liberty Market', $boot->json('branches.0.address'));
    }

    public function test_sale_snapshot_keeps_the_header_it_was_issued_with(): void
    {
        $this->save(['footer_message' => 'Old footer'])->assertOk();
        DB::table('branches')->where('id', $this->branchId)->update(['address' => 'Branch Road 1']);
        $p = $this->product();
        $shift = $this->shift();
        $payload = $this->sale($p, $shift);
        $sale = $this->postJson('/api/v1/operations/sales', $payload)->assertCreated()
            ->assertJsonPath('receipt_header.footer_message', 'Old footer')->assertJsonPath('receipt_header.address', 'Branch Road 1')
            ->assertJsonPath('receipt_header.display_name', 'Mubeen Electronics')->assertJsonPath('cashier_name', 'Mubeen Cashier')
            ->assertJsonPath('business_name', 'Mubeen Store')->json('public_id');
        $this->assertSame('Old footer', json_decode(DB::table('sales')->where('public_id', $sale)->value('receipt_header'), true)['footer_message']);

        $this->save(['footer_message' => 'New footer', 'display_name' => 'Renamed'])->assertOk();
        DB::table('branches')->where('id', $this->branchId)->update(['address' => 'Moved Road 2']);
        $this->getJson("/api/v1/operations/sales/$sale")->assertOk()->assertJsonPath('receipt_header.footer_message', 'Old footer')
            ->assertJsonPath('receipt_header.address', 'Branch Road 1')->assertJsonPath('receipt_header.display_name', 'Mubeen Electronics')->assertJsonPath('cashier_name', 'Mubeen Cashier');
        // An idempotent retry returns the original document, original header included.
        $this->postJson('/api/v1/operations/sales', $payload)->assertCreated()->assertJsonPath('receipt_header.footer_message', 'Old footer');
        // A new sale takes the new settings.
        $this->postJson('/api/v1/operations/sales', $this->sale($p, $shift))->assertCreated()->assertJsonPath('receipt_header.footer_message', 'New footer')->assertJsonPath('receipt_header.address', 'Moved Road 2');
    }

    public function test_offline_synced_sale_snapshots_at_server_acceptance(): void
    {
        $this->save(['footer_message' => 'Synced footer'])->assertOk();
        $p = $this->product();
        $shift = $this->shift();
        $device = (string) Str::uuid();
        $this->postJson('/api/v1/devices', ['device_identifier' => $device, 'name' => 'Counter', 'schema_version' => 1])->assertOk();
        $record = $this->sale($p, $shift, ['channel' => 'offline', 'device_identifier' => $device, 'cashier' => $this->owner->public_id, 'local_sequence' => 1, 'payload_version' => 1, 'client_occurred_at' => now()->toIso8601String()]);
        $this->postJson('/api/v1/operations/sync', ['records' => [$record]])->assertOk()->assertJsonPath('results.0.status', 'accepted')
            ->assertJsonPath('results.0.sale.receipt_header.footer_message', 'Synced footer')->assertJsonPath('results.0.sale.cashier_name', 'Mubeen Cashier');
        $this->assertNotNull(DB::table('sales')->where('public_id', $record['idempotency_key'])->value('receipt_header'));
    }

    public function test_sale_without_snapshot_falls_back_to_current_settings(): void
    {
        $p = $this->product();
        $sale = $this->postJson('/api/v1/operations/sales', $this->sale($p, $this->shift()))->assertCreated()->json('public_id');
        // Simulate a sale finalized before snapshots existed (history is otherwise immutable).
        DB::unprepared('DROP TRIGGER immutable_sales_update');
        DB::table('sales')->where('public_id', $sale)->update(['receipt_header' => null]);
        $this->save(['footer_message' => 'Current footer'])->assertOk();
        DB::table('branches')->where('id', $this->branchId)->update(['address' => 'Branch Road 1']);
        $this->getJson("/api/v1/operations/sales/$sale")->assertOk()->assertJsonPath('receipt_header.footer_message', 'Current footer')
            ->assertJsonPath('receipt_header.address', 'Branch Road 1')->assertJsonPath('receipt_header.tax_number', null)->assertJsonPath('cashier_name', 'Mubeen Cashier');
    }

    public function test_branch_address_overrides_business_address_and_blank_branch_address_does_not(): void
    {
        $this->save()->assertOk();
        $p = $this->product();
        $shift = $this->shift();
        DB::table('branches')->where('id', $this->branchId)->update(['address' => '   ']);
        $this->postJson('/api/v1/operations/sales', $this->sale($p, $shift))->assertCreated()->assertJsonPath('receipt_header.address', 'Shop 4, Main Bazar, Lahore');
        DB::table('branches')->where('id', $this->branchId)->update(['address' => 'DHA Phase 5 branch']);
        $this->postJson('/api/v1/operations/sales', $this->sale($p, $shift))->assertCreated()->assertJsonPath('receipt_header.address', 'DHA Phase 5 branch');
        // Business-level bootstrap keeps the business address; the branch entry carries its own.
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('receipt.address', 'Shop 4, Main Bazar, Lahore')->assertJsonPath('branches.0.address', 'DHA Phase 5 branch');
    }

    public function test_tax_number_line_follows_setting_and_registration_number(): void
    {
        $tax = fn (string $number) => $this->putJson('/api/v1/settings/tax', ['name' => 'GST', 'default_rate' => '17', 'tax_inclusive' => false, 'registration_number' => $number])->assertOk();
        $tax('1234567-8');
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('receipt.tax_label', 'GST No')->assertJsonPath('receipt.tax_number', '1234567-8');
        $this->save(['show_tax_number' => false])->assertOk();
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('receipt.tax_number', null);
        $this->save(['show_tax_number' => true])->assertOk();
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('receipt.tax_number', '1234567-8');
        $tax('');
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('receipt.tax_number', null);
    }

    public function test_return_and_customer_payment_documents_carry_the_current_header(): void
    {
        DB::table('subscriptions')->where('tenant_id', $this->tenant->id)->update(['plan_id' => DB::table('plans')->where('key', 'standard')->value('id')]);
        DB::table('tenant_feature_overrides')->insert(['tenant_id' => $this->tenant->id, 'feature_id' => DB::table('features')->where('key', 'returns')->value('id'), 'enabled' => true]);
        $this->save(['footer_message' => 'Return footer'])->assertOk();
        DB::table('branches')->where('id', $this->branchId)->update(['address' => 'Branch Road 1']);
        $p = $this->product();
        $shift = $this->shift();
        $customer = $this->postJson('/api/v1/operations/customers', ['branch' => $this->branch, 'name' => 'Bilal Traders', 'phone' => '03001234567', 'price_tier' => 'retail', 'marketing_consent' => false, 'credit_limit' => '1000.00'])->assertCreated()->json('public_id');
        $sale = $this->postJson('/api/v1/operations/sales', $this->sale($p, $shift, ['customer' => $customer, 'payments' => [['method' => 'credit', 'amount' => '200.00']]]))->assertCreated()->json('public_id');

        $return = $this->postJson("/api/v1/operations/sales/$sale/returns", ['idempotency_key' => (string) Str::uuid(), 'shift' => $shift, 'reason' => 'Faulty unit', 'lines' => [['product' => $p, 'quantity' => '1.000', 'restock' => true]]])
            ->assertCreated()->assertJsonPath('receipt_header.footer_message', 'Return footer')->assertJsonPath('receipt_header.address', 'Branch Road 1')->json('public_id');
        $this->getJson("/api/v1/operations/returns/$return")->assertOk()->assertJsonPath('receipt_header.footer_message', 'Return footer')->assertJsonPath('receipt_header.display_name', 'Mubeen Electronics');

        $this->postJson("/api/v1/operations/customers/$customer/payments", ['branch' => $this->branch, 'shift' => $shift, 'method' => 'cash', 'amount' => '50.00', 'idempotency_key' => (string) Str::uuid()])
            ->assertSuccessful()->assertJsonPath('payment.receipt_header.footer_message', 'Return footer')->assertJsonPath('payment.receipt_header.address', 'Branch Road 1')
            ->assertJsonPath('payment.receipt_header.show_customer', true);
    }

    public function test_receipt_language_is_validated_exposed_and_snapshotted_per_sale(): void
    {
        $this->save(['language' => 'fr'])->assertUnprocessable()->assertJsonValidationErrors(['language']);
        $this->save(['language' => 'both'])->assertOk()->assertJsonPath('receipt.language', 'both');
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('receipt.language', 'both');
        $p = $this->product();
        $shift = $this->shift();
        $sale = $this->postJson('/api/v1/operations/sales', $this->sale($p, $shift))->assertCreated()->assertJsonPath('receipt_header.language', 'both')->json('public_id');
        $this->save(['language' => 'ur'])->assertOk();
        // Reprints keep the language the sale was issued with; new sales take the new one.
        $this->getJson("/api/v1/operations/sales/$sale")->assertOk()->assertJsonPath('receipt_header.language', 'both');
        $this->postJson('/api/v1/operations/sales', $this->sale($p, $shift))->assertCreated()->assertJsonPath('receipt_header.language', 'ur');
    }
}
