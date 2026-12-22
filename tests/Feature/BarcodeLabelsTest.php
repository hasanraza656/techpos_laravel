<?php

namespace Tests\Feature;

use App\Domain\Operations\ProductBarcodes;
use App\Models\User;
use App\Services\TenantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BarcodeLabelsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/operations/products/barcodes/generate';

    private User $owner;

    private $tenant;

    private string $branch;

    private int $branchId;

    private string $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->owner = User::factory()->create(['name' => 'Owner Person']);
        $this->tenant = app(TenantService::class)->create($this->owner, 'Label Store');
        $this->branch = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->branchId = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('id');
        $this->warehouse = DB::table('warehouses')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->actingAs($this->owner, 'web')->withHeader('X-Tenant-ID', $this->tenant->public_id);
    }

    private function body(string $sku, string $type = 'standard', array $barcodes = [], array $extra = []): array
    {
        return array_replace(['name' => 'Item '.$sku, 'sku' => $sku, 'type' => $type, 'unit' => $type === 'weighted' ? 'kg' : 'piece', 'cost_price' => '60.0000', 'selling_price' => '100.00', 'tax_rate' => '0.0000', 'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true,
            'barcodes' => array_map(fn ($b) => ['barcode' => $b, 'quantity' => '1'], $barcodes)], $extra);
    }

    private function product(string $sku, string $type = 'standard', array $barcodes = [], array $extra = []): string
    {
        return $this->postJson('/api/v1/operations/products', $this->body($sku, $type, $barcodes, $extra))->assertCreated()->json('public_id');
    }

    private function row(string $uuid): object
    {
        return DB::table('products')->where('public_id', $uuid)->first();
    }

    private function staff(array $permissions, bool $businessWide = false): User
    {
        $user = User::factory()->create();
        DB::table('tenant_users')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id]);
        $role = DB::table('roles')->insertGetId(['tenant_id' => $this->tenant->id, 'public_id' => (string) Str::uuid(), 'name' => 'Custom '.Str::random(6), 'created_at' => now(), 'updated_at' => now()]);
        foreach (DB::table('permissions')->whereIn('key', $permissions)->pluck('id') as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        }
        DB::table('user_role_assignments')->insert(['tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'role_id' => $role, 'branch_id' => $businessWide ? null : $this->branchId]);

        return $user;
    }

    private function actAs(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web');
    }

    public function test_check_digits_follow_ean_rules(): void
    {
        $this->assertSame(1, ProductBarcodes::checkDigit('400638133393'));
        $this->assertSame(4, ProductBarcodes::checkDigit('9638507'));
        $this->assertSame('2200012025000', ProductBarcodes::scaleCode(12, 2500));
        $this->assertSame('2100000000425', ProductBarcodes::inStoreCode(42));
        $this->assertSame(13, strlen(ProductBarcodes::inStoreCode(9999999999)));
    }

    public function test_generates_an_in_store_ean13_and_skips_products_that_have_a_barcode(): void
    {
        $plain = $this->product('PLAIN');
        $coded = $this->product('CODED', 'standard', ['8964000123456']);
        $before = $this->row($plain);
        $results = $this->postJson(self::API, ['products' => [$plain, $coded]])->assertOk()->json('results');
        $code = '21'.str_pad((string) $before->id, 10, '0', STR_PAD_LEFT);
        $code .= ProductBarcodes::checkDigit($code);
        $this->assertSame([
            ['product' => $plain, 'barcode' => $code, 'plu' => null, 'status' => 'generated'],
            ['product' => $coded, 'barcode' => '8964000123456', 'plu' => null, 'status' => 'skipped'],
        ], $results);
        $this->assertMatchesRegularExpression('/^21\d{11}$/', $code);
        // The check digit makes the weighted digit sum a multiple of 10.
        $sum = 0;
        foreach (str_split($code) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
        }
        $this->assertSame(0, $sum % 10);
        $after = $this->row($plain);
        $this->assertSame($before->version + 1, (int) $after->version);
        $this->assertSame(1, (int) $this->row($coded)->version);
        $this->assertDatabaseHas('product_barcodes', ['product_id' => $before->id, 'barcode' => $code, 'quantity' => '1.000']);
        $this->assertDatabaseHas('audit_logs', ['tenant_id' => $this->tenant->id, 'action' => 'products.barcodes_generated']);
        // The cashier's catalog download (product index) and the product form both see it.
        $this->getJson("/api/v1/operations/products?branch={$this->branch}&warehouse={$this->warehouse}&barcode=$code")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.public_id', $plain);
        $this->getJson("/api/v1/operations/products/$plain")->assertOk()->assertJsonPath('barcodes.0.barcode', $code)->assertJsonPath('version', $before->version + 1);
        // Running it again changes nothing.
        $this->postJson(self::API, ['products' => [$plain]])->assertOk()->assertJsonPath('results.0.status', 'skipped')->assertJsonPath('results.0.barcode', $code);
        $this->assertSame($before->version + 1, (int) $this->row($plain)->version);
    }

    public function test_weighted_products_get_sequential_unique_plus(): void
    {
        $taken = $this->product('MANUAL', 'weighted', [], ['plu' => 1]);
        $rice = $this->product('RICE', 'weighted');
        $sugar = $this->product('SUGAR', 'weighted', ['2000000000017']);
        $soap = $this->product('SOAP');
        $results = collect($this->postJson(self::API, ['products' => [$rice, $sugar, $soap, $taken]])->assertOk()->json('results'))->keyBy('product');
        $this->assertSame(2, $results[$rice]['plu']);
        $this->assertSame('generated', $results[$rice]['status']);
        // Has a barcode but no PLU yet: only the PLU is assigned.
        $this->assertSame(3, $results[$sugar]['plu']);
        $this->assertSame('generated', $results[$sugar]['status']);
        $this->assertSame('2000000000017', $results[$sugar]['barcode']);
        $this->assertSame(1, DB::table('product_barcodes')->where('product_id', $this->row($sugar)->id)->count());
        $this->assertNull($results[$soap]['plu']);
        $this->assertSame('generated', $results[$soap]['status']);
        // Already had a PLU, but no barcode yet.
        $this->assertSame(1, $results[$taken]['plu']);
        $this->assertSame('generated', $results[$taken]['status']);
        $this->getJson("/api/v1/operations/products?branch={$this->branch}&warehouse={$this->warehouse}&q=RICE")->assertOk()->assertJsonPath('data.0.plu', 2);
        $this->getJson("/api/v1/operations/products/$sugar")->assertOk()->assertJsonPath('plu', 3);
        $this->getJson("/api/v1/operations/products/$soap")->assertOk()->assertJsonPath('plu', null);
        // Gaps are filled first.
        DB::table('products')->where('public_id', $taken)->update(['plu' => 50]);
        $flour = $this->product('FLOUR', 'weighted');
        $this->postJson(self::API, ['products' => [$flour]])->assertOk()->assertJsonPath('results.0.plu', 1);
    }

    public function test_plu_validation_on_product_save(): void
    {
        $this->postJson('/api/v1/operations/products', $this->body('STD', 'standard', [], ['plu' => 5]))->assertUnprocessable()->assertJsonValidationErrors('plu');
        foreach ([0, 100000, 'abc', 1.5] as $bad) {
            $this->postJson('/api/v1/operations/products', $this->body('W'.Str::random(4), 'weighted', [], ['plu' => $bad]))->assertUnprocessable()->assertJsonValidationErrors('plu');
        }
        $rice = $this->product('RICE', 'weighted', [], ['plu' => 99999]);
        $this->postJson('/api/v1/operations/products', $this->body('DAL', 'weighted', [], ['plu' => 99999]))->assertUnprocessable()->assertJsonValidationErrors('plu');
        $this->getJson("/api/v1/operations/products/$rice")->assertOk()->assertJsonPath('plu', 99999)->assertJsonPath('track_expiry', false);
        // Saving without the key (older clients, CSV import) keeps the PLU; null clears it.
        $this->putJson("/api/v1/operations/products/$rice", $this->body('RICE', 'weighted', [], ['version' => 1, 'name' => 'Basmati']))->assertOk();
        $this->assertSame(99999, (int) $this->row($rice)->plu);
        $this->putJson("/api/v1/operations/products/$rice", $this->body('RICE', 'weighted', [], ['version' => 2, 'plu' => 7]))->assertOk();
        $this->assertSame(7, (int) $this->row($rice)->plu);
        $this->putJson("/api/v1/operations/products/$rice", $this->body('RICE', 'weighted', [], ['version' => 3, 'plu' => null]))->assertOk();
        $this->assertNull($this->row($rice)->plu);
        // A product that stops being weighted loses its PLU.
        $this->putJson("/api/v1/operations/products/$rice", $this->body('RICE', 'weighted', [], ['version' => 4, 'plu' => 8]))->assertOk();
        $this->putJson("/api/v1/operations/products/$rice", $this->body('RICE', 'standard', [], ['version' => 5]))->assertOk();
        $this->assertNull($this->row($rice)->plu);
    }

    public function test_in_store_code_typed_on_another_product_conflicts_and_nothing_is_saved(): void
    {
        $weighted = $this->product('LOOSE', 'weighted');
        $target = $this->product('TARGET');
        $code = ProductBarcodes::inStoreCode((int) $this->row($target)->id);
        $this->product('SQUATTER', 'standard', [$code]);
        $this->postJson(self::API, ['products' => [$weighted, $target]])->assertStatus(409)->assertJsonPath('message', 'Barcode already in use.');
        // One transaction: the weighted product's PLU and barcode were rolled back too.
        $this->assertNull($this->row($weighted)->plu);
        $this->assertSame(0, DB::table('product_barcodes')->whereIn('product_id', [$this->row($weighted)->id, $this->row($target)->id])->count());
        $this->assertSame(1, (int) $this->row($weighted)->version);
    }

    public function test_validation_and_permissions(): void
    {
        $p = $this->product('ONE');
        $this->postJson(self::API, ['products' => []])->assertUnprocessable()->assertJsonValidationErrors('products');
        $this->postJson(self::API, ['products' => [$p, $p]])->assertUnprocessable()->assertJsonValidationErrors('products');
        $this->postJson(self::API, ['products' => ['not-a-uuid']])->assertUnprocessable();
        $this->postJson(self::API, ['products' => [(string) Str::uuid()]])->assertUnprocessable()->assertJsonValidationErrors('products');
        $this->postJson(self::API, ['products' => array_map(fn () => (string) Str::uuid(), range(1, 501))])->assertUnprocessable()->assertJsonValidationErrors('products');
        // Products are business-wide records: editing needs a business-wide grant, like product saves.
        $this->actAs($this->staff(['products.view']));
        $this->postJson(self::API, ['products' => [$p]])->assertForbidden();
        $this->actAs($this->staff(['products.view', 'products.edit']));
        $this->postJson(self::API, ['products' => [$p]])->assertForbidden();
        $this->actAs($this->staff(['products.view', 'products.edit'], true));
        $this->postJson(self::API, ['products' => [$p]])->assertOk()->assertJsonPath('results.0.status', 'generated');
    }

    public function test_other_tenants_products_are_not_reachable(): void
    {
        $other = User::factory()->create();
        $tenant = app(TenantService::class)->create($other, 'Other Store');
        $foreign = (string) Str::uuid();
        DB::table('products')->insert(['tenant_id' => $tenant->id, 'public_id' => $foreign, 'sku' => 'X', 'name' => 'Foreign', 'selling_price' => '1.00', 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson(self::API, ['products' => [$foreign]])->assertUnprocessable();
        $this->assertSame(0, DB::table('product_barcodes')->where('tenant_id', $tenant->id)->count());
    }
}
