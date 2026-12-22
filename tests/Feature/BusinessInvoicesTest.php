<?php

namespace Tests\Feature;

use App\Domain\Platform\BillingInvoices;
use App\Models\User;
use App\Services\TenantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BusinessInvoicesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private $tenant;

    private $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->owner = User::factory()->create();
        $this->tenant = app(TenantService::class)->create($this->owner, 'Alpha Shop');
        $this->other = app(TenantService::class)->create(User::factory()->create(), 'Beta Shop');
        $this->actAs($this->owner);
    }

    private function actAs(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web')->withHeader('X-Tenant-ID', $this->tenant->public_id);
    }

    private function staff(array $permissions): User
    {
        $user = User::factory()->create();
        DB::table('tenant_users')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id]);
        $role = DB::table('roles')->insertGetId(['tenant_id' => $this->tenant->id, 'public_id' => (string) Str::uuid(), 'name' => 'Custom '.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);
        foreach (DB::table('permissions')->whereIn('key', $permissions)->pluck('id') as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        }
        DB::table('user_role_assignments')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'role_id' => $role, 'branch_id' => null]);

        return $user;
    }

    private function issue(int $tenantId, string $due, string $plan = 'standard'): object
    {
        return DB::transaction(fn () => app(BillingInvoices::class)->issue($tenantId, DB::table('plans')->where('key', $plan)->value('id'), (string) Str::uuid(), $due));
    }

    public function test_owner_lists_only_own_invoices_with_status_and_overdue(): void
    {
        $overdue = $this->issue($this->tenant->id, now()->subDays(3)->toDateString());
        $current = $this->issue($this->tenant->id, now()->addDays(5)->toDateString(), 'premium');
        $foreign = $this->issue($this->other->id, now()->addDays(5)->toDateString());
        DB::table('billing_invoices')->where('id', $current->id)->update(['status' => 'void', 'voided_at' => now(), 'void_reason' => 'Internal staff note', 'updated_at' => now()]);

        $list = $this->getJson('/api/v1/billing/invoices')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('per_page', 20);
        $rows = collect($list->json('data'))->keyBy('public_id');
        $this->assertFalse($rows->has($foreign->public_id));
        $this->assertSame(['public_id', 'number', 'status', 'currency', 'amount', 'issued_on', 'due_on', 'paid_at', 'period_start', 'period_end', 'voided_at', 'plan_name', 'payment', 'payment_status', 'overdue'], array_keys($rows[$overdue->public_id]));
        $this->assertSame('5000.00', $rows[$overdue->public_id]['amount']);
        $this->assertSame('issued', $rows[$overdue->public_id]['status']);
        $this->assertTrue($rows[$overdue->public_id]['overdue']);
        $this->assertSame('void', $rows[$current->public_id]['status']);
        $this->assertFalse($rows[$current->public_id]['overdue']);
        $this->assertStringNotContainsString('Internal staff note', $list->getContent());

        $this->getJson('/api/v1/billing/invoices?status=overdue')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.public_id', $overdue->public_id);
        $this->getJson('/api/v1/billing/invoices?status=paid')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/billing/invoices?status=draft')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_document_is_printable_html_or_json_and_tenant_isolated(): void
    {
        $own = $this->issue($this->tenant->id, now()->addDays(5)->toDateString());
        $foreign = $this->issue($this->other->id, now()->addDays(5)->toDateString());

        $html = $this->get("/api/v1/billing/invoices/$own->public_id/document")->assertOk()->assertSee($own->number)->assertSee('Alpha Shop')->assertSee('Standard subscription (one month)');
        $this->assertStringContainsString('text/html', $html->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', $html->headers->get('Cache-Control'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'billing.invoice_document_viewed', 'subject' => $own->public_id, 'tenant_id' => $this->tenant->id]);

        $this->getJson("/api/v1/billing/invoices/$own->public_id/document?format=json")->assertOk()
            ->assertJsonPath('number', $own->number)->assertJsonPath('status', 'issued')->assertJsonPath('bill_to.name', 'Alpha Shop')
            ->assertJsonPath('seller.name', 'Tech POS')->assertJsonPath('lines.0.total', '5000.00')->assertJsonPath('totals.total', '5000.00')->assertJsonPath('plan_name', 'Standard');

        // Another business's invoice is a 404, in both formats.
        $this->get("/api/v1/billing/invoices/$foreign->public_id/document")->assertNotFound();
        $this->getJson("/api/v1/billing/invoices/$foreign->public_id/document?format=json")->assertNotFound();
        $this->getJson('/api/v1/billing/invoices/'.Str::uuid().'/document')->assertNotFound();
    }

    public function test_invoice_permissions_follow_the_subscription_page(): void
    {
        $own = $this->issue($this->tenant->id, now()->addDays(5)->toDateString());
        $this->actAs($this->staff(['sales.create', 'branches.manage']));
        $this->getJson('/api/v1/billing/invoices')->assertForbidden();
        $this->get("/api/v1/billing/invoices/$own->public_id/document")->assertForbidden();

        $this->actAs($this->staff(['subscriptions.view']));
        $this->getJson('/api/v1/billing/invoices')->assertOk()->assertJsonPath('total', 1);
        $this->get("/api/v1/billing/invoices/$own->public_id/document")->assertOk();

        $this->actAs($this->staff(['subscriptions.manage']));
        $this->getJson('/api/v1/billing/invoices')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_payment_request_invoice_is_listed_with_its_payment(): void
    {
        DB::table('payment_methods')->update(['active' => true]);
        $method = DB::table('payment_methods')->value('id');
        $payment = $this->postJson('/api/v1/payments', ['plan_key' => 'standard', 'payment_method_id' => $method])->assertCreated()->json('public_id');
        $this->getJson('/api/v1/billing/invoices')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.payment', $payment)
            ->assertJsonPath('data.0.status', 'issued')->assertJsonPath('data.0.payment_status', 'draft');
    }
}
