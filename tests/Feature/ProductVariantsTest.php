<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TenantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductVariantsTest extends TestCase
{
    use RefreshDatabase;

    private const GROUPS = '/api/v1/operations/product-groups';

    private const PRODUCTS = '/api/v1/operations/products';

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
        $this->tenant = app(TenantService::class)->create($this->owner, 'Mobile Store');
        $this->branch = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->branchId = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('id');
        $this->warehouse = DB::table('warehouses')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->actingAs($this->owner, 'web')->withHeader('X-Tenant-ID', $this->tenant->public_id);
    }

    private function body(array $extra = []): array
    {
        return array_replace([
            'name' => 'Samsung Galaxy A15', 'brand' => 'Samsung', 'idempotency_key' => (string) Str::uuid(),
            'options' => [['name' => 'Colour', 'values' => ['Black', 'Blue']], ['name' => 'Storage', 'values' => ['64GB', '128GB']]],
            'defaults' => ['type' => 'standard', 'unit' => 'piece', 'cost_price' => '35000', 'selling_price' => '38999', 'wholesale_price' => '37500', 'tax_rate' => '0',
                'tax_inclusive' => false, 'reorder_level' => '1', 'track_stock' => true, 'serial_tracking' => 'imei', 'warranty_months' => 12, 'warranty_note' => 'Official warranty'],
            'variants' => [
                ['values' => ['Colour' => 'Black', 'Storage' => '64GB'], 'sku' => 'A15-BLK-64'],
                ['values' => ['Colour' => 'Black', 'Storage' => '128GB'], 'sku' => 'A15-BLK-128', 'selling_price' => '42999', 'barcode' => '8806095000128'],
                ['values' => ['Colour' => 'Blue', 'Storage' => '128GB'], 'sku' => 'A15-BLU-128', 'selling_price' => '42999', 'cost_price' => '38000'],
            ],
        ], $extra);
    }

    private function create(array $extra = []): array
    {
        return $this->postJson(self::GROUPS, $this->body($extra))->assertCreated()->json();
    }

    private function variant(array $group, string $sku): array
    {
        return collect($group['variants'])->firstWhere('sku', $sku);
    }

    private function update(array $group, array $extra = [])
    {
        return $this->putJson(self::GROUPS.'/'.$group['public_id'], array_replace(['name' => $group['name'], 'options' => $group['options'], 'version' => $group['version']], $extra));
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

    private function actAs(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web');
    }

    public function test_creating_a_group_generates_ordinary_variant_products(): void
    {
        $group = $this->create();
        $this->assertSame('Samsung Galaxy A15', $group['name']);
        $this->assertSame([['name' => 'Colour', 'values' => ['Black', 'Blue']], ['name' => 'Storage', 'values' => ['64GB', '128GB']]], $group['options']);
        $this->assertSame(1, $group['version']);
        $this->assertSame(['min' => '38999.00', 'max' => '42999.00'], $group['price_range']);
        $this->assertSame(['A15-BLK-64', 'A15-BLK-128', 'A15-BLU-128'], array_column($group['variants'], 'sku'));
        $this->assertSame(['Samsung Galaxy A15 (Black, 64GB)', 'Samsung Galaxy A15 (Black, 128GB)', 'Samsung Galaxy A15 (Blue, 128GB)'], array_column($group['variants'], 'name'));

        $blk128 = $this->variant($group, 'A15-BLK-128');
        $this->assertSame(['Colour' => 'Black', 'Storage' => '128GB'], $blk128['variant_values']);
        $this->assertSame('42999.00', $blk128['selling_price']);
        $this->assertSame('35000.0000', $blk128['cost_price']);
        $this->assertSame('37500.00', $blk128['wholesale_price']);
        $this->assertSame([['barcode' => '8806095000128', 'quantity' => '1.000']], $blk128['barcodes']);
        $this->assertSame('imei', $blk128['serial_tracking']);
        $this->assertSame(12, $blk128['warranty_months']);
        $this->assertTrue($blk128['active']);
        $this->assertNull($blk128['stock_quantity']);
        $this->assertSame('38000.0000', $this->variant($group, 'A15-BLU-128')['cost_price']);

        $row = DB::table('products')->where('public_id', $blk128['public_id'])->first();
        $groupId = DB::table('product_groups')->where('public_id', $group['public_id'])->value('id');
        $this->assertSame($groupId, (int) $row->group_id);
        $this->assertSame('colour=black|storage=128gb', $row->variant_key);
        $this->assertSame('Samsung', $row->brand);
        $this->assertTrue((bool) $row->track_stock);
        $this->assertSame(1, (int) $row->version);
        // Each variant went through the normal product save (price history, audit).
        $this->assertSame(3, DB::table('product_price_history')->whereIn('product_id', DB::table('products')->where('group_id', $groupId)->pluck('id'))->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'product_group.created')->count());

        // Values are matched case-insensitively and stored with the option's spelling.
        $other = $this->create(['name' => 'Infinix Hot 40', 'variants' => [['values' => ['colour' => 'BLUE', 'STORAGE' => '64gb'], 'sku' => 'HOT40-BLU-64']]]);
        $this->assertSame(['Colour' => 'Blue', 'Storage' => '64GB'], $other['variants'][0]['variant_values']);
        $this->assertSame('Infinix Hot 40 (Blue, 64GB)', $other['variants'][0]['name']);
    }

    public function test_missing_skus_are_suggested_and_made_unique(): void
    {
        $this->postJson(self::PRODUCTS, ['name' => 'Existing', 'sku' => 'SAMGALA15-BLC-64', 'type' => 'standard', 'unit' => 'piece', 'cost_price' => '1', 'selling_price' => '2', 'tax_rate' => '0', 'tax_inclusive' => false, 'reorder_level' => '0', 'active' => true, 'barcodes' => []])->assertCreated();
        $group = $this->create(['variants' => [['values' => ['Colour' => 'Black', 'Storage' => '64GB']], ['values' => ['Colour' => 'Blue', 'Storage' => '128GB'], 'sku' => '']]]);
        $this->assertSame(['SAMGALA15-BLC-64-2', 'SAMGALA15-BLU-128'], array_column($group['variants'], 'sku'));
    }

    public function test_invalid_groups_and_duplicate_combinations_are_rejected(): void
    {
        $this->postJson(self::GROUPS, $this->body(['variants' => [['values' => ['Colour' => 'Black', 'Storage' => '64GB'], 'sku' => 'X1'], ['values' => ['colour' => 'black', 'storage' => '64gb'], 'sku' => 'X2']]]))
            ->assertStatus(422)->assertJsonValidationErrors(['variants.1.values']);
        $this->postJson(self::GROUPS, $this->body(['variants' => [['values' => ['Colour' => 'Red', 'Storage' => '64GB'], 'sku' => 'X1']]]))
            ->assertStatus(422)->assertJsonValidationErrors(['variants.0.values']);
        $this->postJson(self::GROUPS, $this->body(['variants' => [['values' => ['Colour' => 'Black'], 'sku' => 'X1']]]))
            ->assertStatus(422)->assertJsonValidationErrors(['variants.0.values']);
        $this->postJson(self::GROUPS, $this->body(['options' => [['name' => 'Colour', 'values' => ['Black', 'black']]]]))
            ->assertStatus(422)->assertJsonValidationErrors(['options.0.values.1']);
        $this->postJson(self::GROUPS, $this->body(['options' => [['name' => 'Colour', 'values' => ['Black']], ['name' => 'colour', 'values' => ['Blue']]]]))
            ->assertStatus(422)->assertJsonValidationErrors(['options.1.name']);
        $this->postJson(self::GROUPS, $this->body(['options' => [['name' => 'A', 'values' => ['1']], ['name' => 'B', 'values' => ['1']], ['name' => 'C', 'values' => ['1']], ['name' => 'D', 'values' => ['1']]]]))
            ->assertStatus(422)->assertJsonValidationErrors(['options']);
        // Errors from the product rules point at the variant row; nothing is created.
        $this->postJson(self::GROUPS, $this->body(['variants' => [['values' => ['Colour' => 'Black', 'Storage' => '64GB'], 'sku' => 'DUP'], ['values' => ['Colour' => 'Blue', 'Storage' => '64GB'], 'sku' => 'DUP']]]))
            ->assertStatus(422)->assertJsonValidationErrors(['variants.1.sku']);
        $this->postJson(self::GROUPS, $this->body(['variants' => [['values' => ['Colour' => 'Black', 'Storage' => '64GB'], 'sku' => 'P1', 'selling_price' => 'abc']]]))
            ->assertStatus(422)->assertJsonValidationErrors(['variants.0.selling_price']);
        $this->postJson(self::GROUPS, $this->body(['defaults' => ['type' => 'standard', 'unit' => 'piece', 'cost_price' => '1', 'selling_price' => '2', 'tax_rate' => '150', 'tax_inclusive' => false, 'reorder_level' => '0']]))
            ->assertStatus(422)->assertJsonValidationErrors(['defaults.tax_rate']);
        $this->postJson(self::GROUPS, $this->body(['defaults' => ['type' => 'weighted', 'unit' => 'kg', 'cost_price' => '1', 'selling_price' => '2', 'tax_rate' => '0', 'tax_inclusive' => false, 'reorder_level' => '0']]))
            ->assertStatus(422)->assertJsonValidationErrors(['defaults.type']);
        $this->assertSame(0, DB::table('product_groups')->count());
        $this->assertSame(0, DB::table('products')->count());
    }

    public function test_idempotent_create_replays_and_rejects_a_different_payload(): void
    {
        $body = $this->body();
        $first = $this->postJson(self::GROUPS, $body)->assertCreated()->json();
        $again = $this->postJson(self::GROUPS, $body)->assertCreated()->json();
        $this->assertSame($first['public_id'], $again['public_id']);
        $this->assertSame(1, DB::table('product_groups')->count());
        $this->assertSame(3, DB::table('products')->count());
        $this->postJson(self::GROUPS, array_replace($body, ['name' => 'Other']))->assertStatus(409);
    }

    public function test_adding_values_and_variants_later(): void
    {
        $group = $this->create();
        $options = [['name' => 'Colour', 'values' => ['Black', 'Blue', 'Green']], ['name' => 'Storage', 'values' => ['64GB', '128GB']]];
        $updated = $this->update($group, ['options' => $options, 'add_variants' => [
            ['values' => ['Colour' => 'Green', 'Storage' => '128GB'], 'sku' => 'A15-GRN-128', 'selling_price' => '43999'],
            ['values' => ['Colour' => 'Blue', 'Storage' => '64GB'], 'sku' => 'A15-BLU-64', 'barcode' => '8806095000064'],
        ]])->assertOk()->json();
        $this->assertSame(2, $updated['version']);
        $this->assertSame($options, $updated['options']);
        $this->assertSame(['A15-BLK-64', 'A15-BLK-128', 'A15-BLU-64', 'A15-BLU-128', 'A15-GRN-128'], array_column($updated['variants'], 'sku'));
        $green = $this->variant($updated, 'A15-GRN-128');
        $this->assertSame('Samsung Galaxy A15 (Green, 128GB)', $green['name']);
        $this->assertSame('43999.00', $green['selling_price']);
        // New variants inherit the settings of the existing ones.
        $this->assertSame('imei', $green['serial_tracking']);
        $this->assertSame('35000.0000', $green['cost_price']);
        $this->assertSame(12, $green['warranty_months']);
        $this->assertSame('38999.00', $this->variant($updated, 'A15-BLU-64')['selling_price']);
        // Untouched variants keep their version.
        $this->assertSame(1, $this->variant($updated, 'A15-BLK-64')['version']);

        // An existing combination cannot be added again; a stale version is rejected.
        $this->update($updated, ['add_variants' => [['values' => ['Colour' => 'Black', 'Storage' => '64GB'], 'sku' => 'NEW']]])->assertStatus(422)->assertJsonValidationErrors(['add_variants.0.values']);
        $this->update($group)->assertStatus(409);

        // A new option gives every existing variant its first value.
        $more = $this->update($updated, ['options' => array_merge($options, [['name' => 'RAM', 'values' => ['4GB', '6GB']]]), 'add_variants' => [
            ['values' => ['Colour' => 'Black', 'Storage' => '128GB', 'RAM' => '6GB'], 'sku' => 'A15-BLK-128-6'],
        ]])->assertOk()->json();
        $this->assertSame('Samsung Galaxy A15 (Black, 128GB, 4GB)', $this->variant($more, 'A15-BLK-128')['name']);
        $this->assertSame(['Colour' => 'Black', 'Storage' => '128GB', 'RAM' => '4GB'], $this->variant($more, 'A15-BLK-128')['variant_values']);
        $this->assertSame(2, $this->variant($more, 'A15-BLK-128')['version']);
        $this->assertSame('Samsung Galaxy A15 (Black, 128GB, 6GB)', $this->variant($more, 'A15-BLK-128-6')['name']);
        $this->assertSame('colour=black|storage=128gb|ram=4gb', DB::table('products')->where('sku', 'A15-BLK-128')->value('variant_key'));

        // Options cannot be removed.
        $this->update($more, ['options' => $options])->assertStatus(422)->assertJsonValidationErrors(['options']);
    }

    public function test_archiving_variants_and_removing_values(): void
    {
        $group = $this->create();
        $blue = $this->variant($group, 'A15-BLU-128');
        $noBlue = [['name' => 'Colour', 'values' => ['Black']], ['name' => 'Storage', 'values' => ['64GB', '128GB']]];
        // Blue is still used by an active variant.
        $this->update($group, ['options' => $noBlue])->assertStatus(422)->assertJsonValidationErrors(['options']);
        $this->update($group, ['archive_variants' => [(string) Str::uuid()]])->assertStatus(422)->assertJsonValidationErrors(['archive_variants']);

        $updated = $this->update($group, ['options' => $noBlue, 'archive_variants' => [$blue['public_id']]])->assertOk()->json();
        $archived = $this->variant($updated, 'A15-BLU-128');
        $this->assertFalse($archived['active']);
        $this->assertSame(2, $archived['version']);
        $this->assertSame(['min' => '38999.00', 'max' => '42999.00'], $updated['price_range']);
        $this->assertSame($noBlue, $updated['options']);
        // Archived, never deleted.
        $this->assertSame(3, DB::table('products')->whereNull('deleted_at')->count());

        // Hidden from the cashier catalog, listed with include_inactive.
        $skus = collect($this->getJson(self::PRODUCTS.'?branch='.$this->branch.'&warehouse='.$this->warehouse)->assertOk()->json('data'))->pluck('sku');
        $this->assertNotContains('A15-BLU-128', $skus);
        $this->assertContains('A15-BLU-128', collect($this->getJson(self::PRODUCTS.'?include_inactive=1&branch='.$this->branch.'&warehouse='.$this->warehouse)->json('data'))->pluck('sku'));

        // Reactivating through product save needs the value back in the group.
        $product = $this->getJson(self::PRODUCTS.'/'.$archived['public_id'])->assertOk()->json();
        $save = $this->saveBody($product, ['active' => true]);
        $this->putJson(self::PRODUCTS.'/'.$archived['public_id'], $save)->assertStatus(422)->assertJsonValidationErrors(['active']);
        $back = $this->update($updated, ['options' => [['name' => 'Colour', 'values' => ['Black', 'Blue']], ['name' => 'Storage', 'values' => ['64GB', '128GB']]]])->assertOk()->json();
        // Re-adding an archived combination points at reactivation instead.
        $this->update($back, ['add_variants' => [['values' => ['Colour' => 'Blue', 'Storage' => '128GB'], 'sku' => 'AGAIN']]])->assertStatus(422)->assertJsonValidationErrors(['add_variants.0.values']);
        $this->putJson(self::PRODUCTS.'/'.$archived['public_id'], $save)->assertOk();
        $this->assertTrue((bool) DB::table('products')->where('public_id', $archived['public_id'])->value('active'));
    }

    public function test_renaming_the_group_renames_variants_and_bumps_versions(): void
    {
        $category = $this->postJson('/api/v1/operations/categories', ['name' => 'Mobiles'])->assertCreated()->json('public_id');
        $group = $this->create();
        $updated = $this->update($group, ['name' => 'Galaxy A15', 'brand' => 'Samsung PK', 'category' => $category])->assertOk()->json();
        $this->assertSame('Galaxy A15', $updated['name']);
        $this->assertSame('Samsung PK', $updated['brand']);
        $this->assertSame($category, $updated['category']);
        $this->assertSame('Mobiles', $updated['category_name']);
        $this->assertSame(['Galaxy A15 (Black, 64GB)', 'Galaxy A15 (Black, 128GB)', 'Galaxy A15 (Blue, 128GB)'], array_column($updated['variants'], 'name'));
        $this->assertSame([2, 2, 2], array_column($updated['variants'], 'version'));
        $rows = DB::table('products')->where('name', 'like', 'Galaxy A15 (%')->get();
        $this->assertCount(3, $rows);
        $this->assertSame(['Samsung PK'], $rows->pluck('brand')->unique()->values()->all());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'product_group.updated')->count());

        // Omitting brand and category keeps them.
        $kept = $this->update($updated, ['name' => 'Galaxy A15 4G'])->assertOk()->json();
        $this->assertSame('Samsung PK', $kept['brand']);
        $this->assertSame($category, $kept['category']);
        $this->assertSame('Galaxy A15 4G (Black, 64GB)', $kept['variants'][0]['name']);
        $this->assertSame(3, $kept['variants'][0]['version']);
    }

    private function saveBody(array $product, array $extra = []): array
    {
        return array_replace(['name' => $product['name'], 'sku' => $product['sku'], 'brand' => $product['brand'], 'category' => $product['category'], 'type' => $product['type'], 'unit' => $product['unit'],
            'selling_price' => $product['selling_price'], 'wholesale_price' => $product['wholesale_price'], 'tax_rate' => $product['tax_rate'], 'tax_inclusive' => (bool) $product['tax_inclusive'],
            'reorder_level' => $product['reorder_level'], 'active' => (bool) $product['active'], 'version' => $product['version'], 'barcodes' => $product['barcodes']], $extra);
    }

    public function test_product_save_keeps_the_group_link_and_rejects_value_changes(): void
    {
        $group = $this->create();
        $variant = $this->variant($group, 'A15-BLK-64');
        $product = $this->getJson(self::PRODUCTS.'/'.$variant['public_id'])->assertOk()->json();
        $this->assertSame(['public_id' => $group['public_id'], 'name' => 'Samsung Galaxy A15', 'options' => $group['options']], $product['group']);
        $this->assertSame(['Colour' => 'Black', 'Storage' => '64GB'], $product['variant_values']);
        $this->assertArrayNotHasKey('group_id', $product);
        $this->assertArrayNotHasKey('variant_key', $product);

        // Echoing the group and values back unchanged is fine; the link survives a save.
        $this->putJson(self::PRODUCTS.'/'.$variant['public_id'], $this->saveBody($product, ['selling_price' => '37999', 'group' => $group['public_id'], 'variant_values' => ['Colour' => 'Black', 'Storage' => '64GB']]))->assertOk();
        $row = DB::table('products')->where('public_id', $variant['public_id'])->first();
        $this->assertNotNull($row->group_id);
        $this->assertSame('colour=black|storage=64gb', $row->variant_key);
        $this->assertSame('37999.00', bcadd((string) $row->selling_price, '0', 2));

        $product = $this->getJson(self::PRODUCTS.'/'.$variant['public_id'])->json();
        $this->putJson(self::PRODUCTS.'/'.$variant['public_id'], $this->saveBody($product, ['variant_values' => ['Colour' => 'Blue', 'Storage' => '64GB']]))
            ->assertStatus(422)->assertJsonValidationErrors(['variant_values']);
        $other = $this->create(['name' => 'Other phone', 'variants' => [['values' => ['Colour' => 'Black', 'Storage' => '64GB'], 'sku' => 'OTHER-1']]]);
        $this->putJson(self::PRODUCTS.'/'.$variant['public_id'], $this->saveBody($product, ['group' => $other['public_id']]))
            ->assertStatus(422)->assertJsonValidationErrors(['group']);

        // Plain products cannot become variants through product save.
        $this->postJson(self::PRODUCTS, ['name' => 'Plain', 'sku' => 'PLAIN', 'type' => 'standard', 'unit' => 'piece', 'cost_price' => '1', 'selling_price' => '2', 'tax_rate' => '0', 'tax_inclusive' => false, 'reorder_level' => '0', 'active' => true, 'barcodes' => [],
            'variant_values' => ['Colour' => 'Black']])->assertStatus(422)->assertJsonValidationErrors(['variant_values']);
        $plain = $this->postJson(self::PRODUCTS, ['name' => 'Plain', 'sku' => 'PLAIN', 'type' => 'standard', 'unit' => 'piece', 'cost_price' => '1', 'selling_price' => '2', 'tax_rate' => '0', 'tax_inclusive' => false, 'reorder_level' => '0', 'active' => true, 'barcodes' => [],
            'group' => null, 'variant_values' => null])->assertCreated()->json('public_id');
        $plainProduct = $this->getJson(self::PRODUCTS.'/'.$plain)->json();
        $this->assertNull($plainProduct['group']);
        $this->assertNull($plainProduct['variant_values']);
    }

    public function test_cashier_catalog_includes_group_info_and_finds_variants_by_barcode(): void
    {
        $group = $this->create();
        $this->postJson(self::PRODUCTS, ['name' => 'Charger', 'sku' => 'CHG', 'type' => 'standard', 'unit' => 'piece', 'cost_price' => '1', 'selling_price' => '2', 'tax_rate' => '0', 'tax_inclusive' => false, 'reorder_level' => '0', 'active' => true, 'barcodes' => []])->assertCreated();
        $query = '?branch='.$this->branch.'&warehouse='.$this->warehouse;
        $rows = collect($this->getJson(self::PRODUCTS.$query)->assertOk()->json('data'))->keyBy('sku');
        $this->assertNull($rows['CHG']['group']);
        $this->assertNull($rows['CHG']['variant_values']);
        $this->assertArrayNotHasKey('group_id', $rows['CHG']);
        $this->assertSame(['public_id' => $group['public_id'], 'name' => 'Samsung Galaxy A15', 'options' => $group['options']], $rows['A15-BLK-128']['group']);
        $this->assertSame(['Colour' => 'Black', 'Storage' => '128GB'], $rows['A15-BLK-128']['variant_values']);

        $scan = $this->getJson(self::PRODUCTS.$query.'&barcode=8806095000128')->assertOk()->json('data');
        $this->assertSame(['A15-BLK-128'], array_column($scan, 'sku'));
        $this->assertSame(['A15-BLU-128'], array_column($this->getJson(self::PRODUCTS.$query.'&q=A15-BLU')->json('data'), 'sku'));
        $this->assertCount(3, $this->getJson(self::PRODUCTS.$query.'&q=Galaxy')->json('data'));
        $this->assertCount(3, $this->getJson(self::PRODUCTS.$query.'&group='.$group['public_id'])->json('data'));
    }

    public function test_variants_hold_stock_like_any_product(): void
    {
        $group = $this->create(['defaults' => ['type' => 'standard', 'unit' => 'piece', 'cost_price' => '100', 'selling_price' => '150', 'tax_rate' => '0', 'tax_inclusive' => false, 'reorder_level' => '0']]);
        $variant = $this->variant($group, 'A15-BLK-64');
        $this->postJson('/api/v1/operations/inventory/adjustments', ['branch' => $this->branch, 'warehouse' => $this->warehouse, 'product' => $variant['public_id'], 'quantity' => '5',
            'unit_cost' => '100.0000', 'type' => 'opening_stock', 'reason' => 'Opening stock', 'idempotency_key' => (string) Str::uuid()])->assertSuccessful();
        $detail = $this->getJson(self::GROUPS.'/'.$group['public_id'].'?warehouse='.$this->warehouse)->assertOk()->json();
        $this->assertSame('5.000', $this->variant($detail, 'A15-BLK-64')['stock_quantity']);
        $this->assertSame('0.000', $this->variant($detail, 'A15-BLK-128')['stock_quantity']);
        $this->getJson(self::GROUPS.'/'.$group['public_id'].'?warehouse='.Str::uuid())->assertNotFound();
        $this->getJson(self::GROUPS.'/'.Str::uuid())->assertNotFound();
    }

    public function test_permissions(): void
    {
        $group = $this->create();
        $viewer = $this->staff(['products.view']);
        $this->actAs($viewer);
        $this->getJson(self::GROUPS.'/'.$group['public_id'])->assertOk()->assertJsonMissingPath('variants.0.cost_price');
        $this->postJson(self::GROUPS, $this->body(['name' => 'X']))->assertForbidden();
        $this->update($group, ['name' => 'Renamed'])->assertForbidden();

        $editor = $this->staff(['products.view', 'products.edit']);
        $this->actAs($editor);
        $renamed = $this->update($group, ['name' => 'Renamed'])->assertOk()->json();
        // Adding variants needs products.create as well.
        $this->update($renamed, ['options' => [['name' => 'Colour', 'values' => ['Black', 'Blue']], ['name' => 'Storage', 'values' => ['64GB', '128GB']]],
            'add_variants' => [['values' => ['Colour' => 'Blue', 'Storage' => '64GB'], 'sku' => 'NEW-1']]])->assertForbidden();
        $this->assertSame(3, DB::table('products')->count());

        $nobody = $this->staff([]);
        $this->actAs($nobody);
        $this->getJson(self::GROUPS.'/'.$group['public_id'])->assertForbidden();

        // Another business cannot see the group.
        $other = User::factory()->create();
        $tenant = app(TenantService::class)->create($other, 'Other Store');
        $this->actAs($other);
        $this->withHeader('X-Tenant-ID', $tenant->public_id)->getJson(self::GROUPS.'/'.$group['public_id'])->assertNotFound();
    }
}
