<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RoleTemplates;
use App\Services\TenantService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockCountTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/operations/stock-counts';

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
        $this->tenant = app(TenantService::class)->create($this->owner, 'Ginti Store');
        $this->branch = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->branchId = DB::table('branches')->where('tenant_id', $this->tenant->id)->value('id');
        $this->warehouse = DB::table('warehouses')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->warehouseId = DB::table('warehouses')->where('tenant_id', $this->tenant->id)->value('id');
        $this->register = DB::table('registers')->where('tenant_id', $this->tenant->id)->value('public_id');
        $this->actingAs($this->owner, 'web')->withHeader('X-Tenant-ID', $this->tenant->public_id);
    }

    private function product(string $sku, string $type = 'standard', ?string $opening = '10.000', ?string $category = null, string $cost = '60.0000', array $barcodes = []): string
    {
        $p = $this->postJson('/api/v1/operations/products', ['name' => 'Item '.$sku, 'sku' => $sku, 'type' => $type, 'unit' => $type === 'weighted' ? 'kg' : 'piece', 'category' => $category, 'cost_price' => $cost, 'selling_price' => '100.00', 'tax_rate' => '0.0000', 'tax_inclusive' => false, 'reorder_level' => '0.000', 'active' => true, 'barcodes' => array_map(fn ($b) => ['barcode' => $b, 'quantity' => '1'], $barcodes)])->assertCreated()->json('public_id');
        if ($opening !== null) {
            $this->postJson('/api/v1/operations/inventory/adjustments', ['branch' => $this->branch, 'warehouse' => $this->warehouse, 'product' => $p, 'quantity' => $opening, 'unit_cost' => $cost, 'type' => 'opening_stock', 'reason' => 'Initial count', 'idempotency_key' => (string) Str::uuid()])->assertCreated();
        }

        return $p;
    }

    private function category(string $name, ?string $parent = null): string
    {
        $uuid = $this->postJson('/api/v1/operations/categories', ['name' => $name])->assertCreated()->json('public_id');
        if ($parent) {
            DB::table('product_categories')->where('public_id', $uuid)->update(['parent_id' => DB::table('product_categories')->where('public_id', $parent)->value('id')]);
        }

        return $uuid;
    }

    private function start(array $body = [])
    {
        return $this->postJson(self::API, array_replace(['branch' => $this->branch, 'warehouse' => $this->warehouse, 'scope' => 'all', 'idempotency_key' => (string) Str::uuid()], $body));
    }

    private function save(string $count, array $lines)
    {
        return $this->putJson(self::API."/$count/lines", ['lines' => $lines]);
    }

    private function complete(string $count, ?string $key = null, ?string $note = null)
    {
        return $this->postJson(self::API."/$count/complete", ['idempotency_key' => $key ?? (string) Str::uuid(), 'note' => $note]);
    }

    /** [quantity, cost_value] in the default warehouse. */
    private function stock(string $product): array
    {
        $row = DB::table('stock_balances')->where('warehouse_id', $this->warehouseId)->where('product_id', DB::table('products')->where('public_id', $product)->value('id'))->first();

        return [bcadd((string) $row->quantity, '0', 3), bcadd((string) $row->cost_value, '0', 4)];
    }

    private function lines(string $count, string $query = ''): array
    {
        return collect($this->getJson(self::API."/$count/lines".$query)->assertOk()->json('data'))->keyBy('product.public_id')->all();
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

    private function sell(string $product, string $quantity): void
    {
        $shift = DB::table('register_shifts')->where('tenant_id', $this->tenant->id)->whereNull('closed_at')->value('public_id')
            ?? $this->postJson('/api/v1/operations/shifts', ['branch' => $this->branch, 'register' => $this->register, 'opening_float' => '0.00', 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('public_id');
        $this->postJson('/api/v1/operations/sales', ['idempotency_key' => (string) Str::uuid(), 'branch' => $this->branch, 'warehouse' => $this->warehouse, 'shift' => $shift, 'lines' => [['product' => $product, 'quantity' => $quantity, 'expected_unit_price' => '100.00']], 'cart_discount' => '0.00', 'payments' => [['method' => 'cash', 'amount' => bcmul($quantity, '100', 2)]]])->assertCreated();
    }

    public function test_permission_catalog_templates_and_bootstrap(): void
    {
        $this->assertDatabaseHas('permissions', ['key' => 'inventory.count', 'module' => 'inventory', 'name' => 'Count stock']);
        $templates = RoleTemplates::all();
        $this->assertContains('inventory.count', $templates['Inventory Manager']);
        $this->assertContains('inventory.count', $templates['Branch Manager']);
        $this->assertContains('inventory.count', $templates['Business Admin']);
        $this->assertNotContains('inventory.count', $templates['Cashier']);
        // A counter with only Count stock still sees the branch in bootstrap.
        $this->actAs($this->staff(['inventory.count']));
        $this->getJson('/api/v1/operations/bootstrap')->assertOk()->assertJsonPath('branches.0.permissions', ['inventory.count'])->assertJsonPath('modules.inventory', true);
    }

    public function test_migration_grants_count_to_existing_roles_that_adjust_inventory(): void
    {
        $adjust = DB::table('permissions')->where('key', 'inventory.adjust')->value('id');
        $count = DB::table('permissions')->where('key', 'inventory.count')->value('id');
        $role = DB::table('roles')->where('tenant_id', $this->tenant->id)->where('name', 'Inventory Manager')->value('id');
        $cashier = DB::table('roles')->where('tenant_id', $this->tenant->id)->where('name', 'Cashier')->value('id');
        DB::table('role_permissions')->where('permission_id', $count)->delete();
        DB::table('permissions')->where('id', $count)->delete();
        $migration = require database_path('migrations/2026_12_22_000017_create_stock_counts.php');
        $migration->down();
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('stock_counts'));
        $migration->up();
        $count = DB::table('permissions')->where('key', 'inventory.count')->value('id');
        $this->assertTrue(DB::table('role_permissions')->where('role_id', $role)->where('permission_id', $adjust)->exists());
        $this->assertTrue(DB::table('role_permissions')->where('role_id', $role)->where('permission_id', $count)->exists());
        $this->assertFalse(DB::table('role_permissions')->where('role_id', $cashier)->where('permission_id', $count)->exists());
    }

    public function test_start_all_category_and_products_scopes(): void
    {
        $drinks = $this->category('Drinks');
        $cold = $this->category('Cold drinks', $drinks);
        $a = $this->product('A1', category: $drinks);
        $b = $this->product('B1', category: $cold);
        $c = $this->product('C1');
        $this->product('SRV', 'service', null);
        $gone = $this->product('GONE');
        DB::table('products')->where('public_id', $gone)->update(['deleted_at' => now()]);

        $all = $this->start()->assertCreated()
            ->assertJsonPath('status', 'in_progress')->assertJsonPath('scope', 'all')->assertJsonPath('category', null)->assertJsonPath('blind', false)
            ->assertJsonPath('warehouse.public_id', $this->warehouse)->assertJsonPath('branch.public_id', $this->branch)->assertJsonPath('created_by', 'Owner Person')
            ->assertJsonPath('progress', ['total' => 3, 'counted' => 0])
            ->assertJsonPath('can', ['count' => true, 'manage' => true, 'view_cost' => true, 'see_expected' => true])
            ->assertJsonPath('summary.total', 3)->assertJsonPath('summary.uncounted', 3)->assertJsonPath('summary.net_value', '0.0000')->json();
        $this->assertMatchesRegularExpression('/^TP-CNT-\d{6}-[0-9A-F]{32}$/', $all['number']);
        $this->assertSame([$a, $b, $c], array_keys($this->lines($all['public_id'])));
        $this->postJson(self::API."/{$all['public_id']}/cancel", ['reason' => 'Wrong day'])->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('cancel_reason', 'Wrong day');

        // Fields of other scopes are ignored.
        $byCategory = $this->start(['scope' => 'category', 'category' => $drinks, 'products' => []])->assertCreated()
            ->assertJsonPath('category.public_id', $drinks)->assertJsonPath('category.name', 'Drinks')->assertJsonPath('progress.total', 2)->json('public_id');
        $this->postJson(self::API."/$byCategory/cancel", ['reason' => 'Next'])->assertOk();

        $this->start(['scope' => 'products', 'products' => [$c, $a]])->assertCreated()->assertJsonPath('progress.total', 2);
        $this->getJson(self::API.'?branch='.$this->branch)->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.scope', 'products')
            ->assertJsonPath('data.0.progress', ['total' => 2, 'counted' => 0])->assertJsonPath('data.2.status', 'cancelled');
        $this->getJson(self::API.'?branch='.$this->branch.'&status=cancelled&warehouse='.$this->warehouse)->assertOk()->assertJsonCount(2, 'data');
        $this->assertDatabaseHas('audit_logs', ['action' => 'stock_count.started']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'stock_count.cancelled']);
    }

    public function test_start_rejects_empty_or_invalid_scope_and_second_open_count(): void
    {
        $empty = $this->category('Empty');
        $service = $this->product('SRV', 'service', null);
        $this->start()->assertUnprocessable()->assertJsonValidationErrors('scope')->assertJsonPath('errors.scope.0', 'No stock-tracked products in this scope.');
        $this->start(['scope' => 'category', 'category' => $empty])->assertUnprocessable()->assertJsonValidationErrors('scope');
        $this->start(['scope' => 'category'])->assertUnprocessable()->assertJsonValidationErrors('category');
        $this->start(['scope' => 'products', 'products' => []])->assertUnprocessable()->assertJsonValidationErrors('products');
        $this->start(['scope' => 'products', 'products' => [$service]])->assertUnprocessable()->assertJsonValidationErrors('products');
        $p = $this->product('P1');
        $this->start(['scope' => 'products', 'products' => [$p, $p]])->assertUnprocessable()->assertJsonValidationErrors('products');
        $this->start(['scope' => 'products', 'products' => [(string) Str::uuid()]])->assertUnprocessable()->assertJsonValidationErrors('products');
        $number = $this->start()->assertCreated()->json('number');
        $this->start()->assertUnprocessable()->assertJsonValidationErrors('warehouse')->assertJsonPath('errors.warehouse.0', "Stock count $number is already in progress for this warehouse. Complete or cancel it first.");
    }

    public function test_start_is_idempotent_and_rejects_a_reused_key(): void
    {
        $this->product('P1');
        $key = (string) Str::uuid();
        $first = $this->start(['idempotency_key' => $key, 'note' => 'Monthly'])->assertCreated()->assertJsonMissingPath('replayed')->json('public_id');
        $this->start(['idempotency_key' => $key, 'note' => 'Monthly'])->assertOk()->assertJsonPath('public_id', $first)->assertJsonPath('replayed', true);
        $this->start(['idempotency_key' => $key, 'note' => 'Different'])->assertStatus(409);
        $this->assertSame(1, DB::table('stock_counts')->count());
    }

    public function test_permissions_and_module_gate(): void
    {
        $p = $this->product('P1');
        $count = $this->start()->assertCreated()->json('public_id');
        $counter = $this->staff(['inventory.count']);
        $this->actAs($counter);
        $this->start()->assertForbidden();
        $this->getJson(self::API.'?branch='.$this->branch)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::API."/$count")->assertOk()->assertJsonPath('can', ['count' => true, 'manage' => false, 'view_cost' => false, 'see_expected' => true]);
        $this->save($count, [['product' => $p, 'counted_quantity' => '9']])->assertOk()->assertJsonPath('lines.0.counted_quantity', '9.000')->assertJsonPath('progress', ['total' => 1, 'counted' => 1]);
        $this->complete($count)->assertForbidden();
        $this->postJson(self::API."/$count/cancel", ['reason' => 'Nope'])->assertForbidden();

        $this->actAs($this->staff(['products.view', 'sales.create']));
        $this->getJson(self::API.'?branch='.$this->branch)->assertForbidden();
        $this->getJson(self::API."/$count")->assertForbidden();
        $this->getJson(self::API."/$count/lines")->assertForbidden();
        $this->getJson(self::API."/$count/lookup?code=P1")->assertForbidden();
        $this->save($count, [['product' => $p, 'counted_quantity' => '1']])->assertForbidden();

        $this->actAs($this->owner);
        $feature = DB::table('features')->where('key', 'inventory')->value('id');
        DB::table('tenant_feature_overrides')->insert(['tenant_id' => $this->tenant->id, 'feature_id' => $feature, 'enabled' => false]);
        $this->getJson(self::API.'?branch='.$this->branch)->assertForbidden();
        $this->getJson(self::API."/$count")->assertForbidden();
        $this->save($count, [['product' => $p, 'counted_quantity' => '1']])->assertForbidden();
        $this->complete($count)->assertForbidden();
        $this->start()->assertForbidden();
    }

    public function test_other_tenants_cannot_reach_a_count(): void
    {
        $p = $this->product('P1');
        $count = $this->start()->assertCreated()->json('public_id');
        $stranger = User::factory()->create();
        $other = app(TenantService::class)->create($stranger, 'Other Store');
        $this->app['auth']->forgetGuards();
        $this->actingAs($stranger, 'web')->withHeader('X-Tenant-ID', $other->public_id);
        $this->getJson(self::API."/$count")->assertNotFound();
        $this->getJson(self::API."/$count/lines")->assertNotFound();
        $this->save($count, [['product' => $p, 'counted_quantity' => '1']])->assertNotFound();
        $this->complete($count)->assertNotFound();
        $this->getJson(self::API.'?branch='.$this->branch)->assertNotFound();
    }

    public function test_expected_is_snapshotted_on_first_count_kept_on_correction_and_cleared_on_recount(): void
    {
        $p = $this->product('P1');
        $count = $this->start()->assertCreated()->json('public_id');
        $this->getJson(self::API."/$count/lines")->assertOk()->assertJsonPath('data.0.expected_quantity', null)->assertJsonPath('data.0.current_quantity', '10.000')->assertJsonPath('data.0.counted_quantity', null);
        $this->save($count, [['product' => $p, 'counted_quantity' => '8', 'note' => 'Shelf A']])->assertOk()
            ->assertJsonPath('lines.0.expected_quantity', '10.000')->assertJsonPath('lines.0.variance_quantity', '-2.000')->assertJsonPath('lines.0.counted_by', 'Owner Person')
            ->assertJsonPath('lines.0.unit_cost', '60.0000')->assertJsonPath('lines.0.variance_value', '-120.0000')->assertJsonPath('lines.0.note', 'Shelf A')
            ->assertJsonPath('lines.0.product.sku', 'P1')->assertJsonPath('lines.0.product.unit', 'piece');
        $this->sell($p, '3.000');
        // A correction keeps the first snapshot even though stock moved since.
        $this->save($count, [['product' => $p, 'counted_quantity' => '7']])->assertOk()
            ->assertJsonPath('lines.0.expected_quantity', '10.000')->assertJsonPath('lines.0.current_quantity', '7.000')->assertJsonPath('lines.0.variance_quantity', '-3.000')->assertJsonPath('lines.0.note', 'Shelf A');
        // Recount clears the snapshot; the next count re-snapshots current stock.
        $this->save($count, [['product' => $p, 'counted_quantity' => null]])->assertOk()
            ->assertJsonPath('lines.0.expected_quantity', null)->assertJsonPath('lines.0.counted_quantity', null)->assertJsonPath('lines.0.counted_at', null)->assertJsonPath('progress.counted', 0);
        $this->save($count, [['product' => $p, 'counted_quantity' => '7', 'note' => null]])->assertOk()
            ->assertJsonPath('lines.0.expected_quantity', '7.000')->assertJsonPath('lines.0.variance_quantity', '0.000')->assertJsonPath('lines.0.note', null);
    }

    public function test_sale_during_count_completion_applies_variance_to_current_balance(): void
    {
        $p = $this->product('P1');
        $count = $this->start()->assertCreated()->json('public_id');
        $this->save($count, [['product' => $p, 'counted_quantity' => '8']])->assertOk();
        // Two sold after counting: the shelf had 8, now 6; the system goes 10 -> 8 and the count must land on 6.
        $this->sell($p, '2.000');
        $this->complete($count)->assertOk()->assertJsonPath('status', 'completed')
            ->assertJsonPath('summary.with_variance', 1)->assertJsonPath('summary.shortage_quantity', '-2.000')->assertJsonPath('summary.shortage_value', '-120.0000')->assertJsonPath('summary.net_value', '-120.0000');
        $this->assertSame(['6.000', '360.0000'], $this->stock($p));
        $movement = DB::table('inventory_movements')->where('source_type', 'stock_count')->sole();
        $this->assertSame('count', $movement->type);
        $this->assertSame('-2.000', bcadd((string) $movement->quantity, '0', 3));
        $this->assertStringStartsWith('Stock count TP-CNT-', $movement->reason);
    }

    public function test_complete_posts_one_movement_per_product_leaves_uncounted_alone_and_uses_average_cost(): void
    {
        $up = $this->product('UP', opening: '10.000', cost: '50.0000');
        // Second receipt at a different cost: average becomes (10*50 + 10*70) / 20 = 60.
        $this->postJson('/api/v1/operations/inventory/adjustments', ['branch' => $this->branch, 'warehouse' => $this->warehouse, 'product' => $up, 'quantity' => '10.000', 'unit_cost' => '70.0000', 'type' => 'opening_stock', 'reason' => 'More', 'idempotency_key' => (string) Str::uuid()])->assertCreated();
        $down = $this->product('DOWN', opening: '5.000');
        $same = $this->product('SAME', opening: '4.000');
        $untouched = $this->product('UNTOUCHED', opening: '9.000');
        $fresh = $this->product('FRESH', opening: null, cost: '25.0000');
        $count = $this->start()->assertCreated()->json('public_id');
        $this->save($count, [
            ['product' => $up, 'counted_quantity' => '23', 'note' => 'Back store'], ['product' => $down, 'counted_quantity' => '3'],
            ['product' => $same, 'counted_quantity' => '4'], ['product' => $fresh, 'counted_quantity' => '2'],
        ])->assertOk()->assertJsonPath('progress', ['total' => 5, 'counted' => 4]);
        $this->getJson(self::API."/$count")->assertOk()->assertJsonPath('summary', [
            'total' => 5, 'counted' => 4, 'uncounted' => 1, 'with_variance' => 3, 'surplus_quantity' => '5.000', 'shortage_quantity' => '-2.000',
            'surplus_value' => '230.0000', 'shortage_value' => '-120.0000', 'net_value' => '110.0000',
        ]);
        $key = (string) Str::uuid();
        $done = $this->complete($count, $key, 'Year end')->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('completion_note', 'Year end')
            ->assertJsonPath('completed_by', 'Owner Person')->assertJsonPath('can.count', false)->assertJsonPath('can.manage', false)->json();
        $this->assertSame(['total' => 5, 'counted' => 4, 'uncounted' => 1, 'with_variance' => 3, 'surplus_quantity' => '5.000', 'shortage_quantity' => '-2.000', 'surplus_value' => '230.0000', 'shortage_value' => '-120.0000', 'net_value' => '110.0000'], $done['summary']);
        $this->assertSame(['23.000', '1380.0000'], $this->stock($up));
        $this->assertSame(['3.000', '180.0000'], $this->stock($down));
        $this->assertSame(['4.000', '240.0000'], $this->stock($same));
        $this->assertSame(['9.000', '540.0000'], $this->stock($untouched));
        $this->assertSame(['2.000', '50.0000'], $this->stock($fresh));
        $movements = DB::table('inventory_movements')->where('source_type', 'stock_count')->where('source_id', $count)->get();
        $this->assertCount(3, $movements);
        $this->assertSame(['count'], $movements->pluck('type')->unique()->values()->all());
        $this->assertStringEndsWith(': Back store', $movements->firstWhere('product_id', DB::table('products')->where('public_id', $up)->value('id'))->reason);
        $lines = $this->lines($count);
        $this->assertSame('3.000', $lines[$up]['variance_quantity']);
        $this->assertSame('60.0000', $lines[$up]['unit_cost']);
        $this->assertSame('180.0000', $lines[$up]['variance_value']);
        $this->assertSame('0.000', $lines[$same]['variance_quantity']);
        $this->assertSame('0.0000', $lines[$same]['variance_value']);
        $this->assertNull($lines[$untouched]['counted_quantity']);
        $this->assertNull($lines[$untouched]['variance_quantity']);
        $this->assertNull($lines[$up]['current_quantity']);
        $this->assertSame([$down, $fresh, $up], array_keys($this->lines($count, '?filter=variance')));
        $this->assertSame([$untouched], array_keys($this->lines($count, '?filter=uncounted')));
        $this->assertDatabaseHas('audit_logs', ['action' => 'stock_count.completed', 'subject' => $count]);

        // Replay with the same key returns the completed count; a different key conflicts.
        $this->complete($count, $key)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('status', 'completed');
        $this->complete($count)->assertStatus(409);
        $this->assertCount(3, DB::table('inventory_movements')->where('source_type', 'stock_count')->get());
        $this->getJson('/api/v1/operations/inventory/movements?branch='.$this->branch.'&warehouse='.$this->warehouse)->assertOk()->assertJsonPath('data.0.type', 'count')->assertJsonPath('data.0.source_type', 'stock_count');
    }

    public function test_completion_requires_a_counted_line_and_rolls_back_when_any_line_fails(): void
    {
        $a = $this->product('A1');
        $b = $this->product('B1');
        $count = $this->start()->assertCreated()->json('public_id');
        $this->complete($count)->assertUnprocessable()->assertJsonPath('errors.lines.0', 'Count at least one item before completing.');
        $this->save($count, [['product' => $a, 'counted_quantity' => '12'], ['product' => $b, 'counted_quantity' => '1']])->assertOk();
        // B became a service after it was counted: nothing may be applied.
        DB::table('products')->where('public_id', $b)->update(['track_stock' => false]);
        $this->complete($count)->assertUnprocessable()->assertJsonValidationErrors('lines');
        $this->assertSame(['10.000', '600.0000'], $this->stock($a));
        $this->assertSame(0, DB::table('inventory_movements')->where('source_type', 'stock_count')->count());
        $this->assertSame('in_progress', DB::table('stock_counts')->where('public_id', $count)->value('status'));
        // Recount clears B, then completion succeeds.
        $this->save($count, [['product' => $b, 'counted_quantity' => null]])->assertOk();
        $this->complete($count)->assertOk();
        $this->assertSame(['12.000', '720.0000'], $this->stock($a));
    }

    public function test_completion_fails_with_the_product_named_when_stock_would_go_negative(): void
    {
        $a = $this->product('A1');
        $b = $this->product('B1');
        $count = $this->start()->assertCreated()->json('public_id');
        $this->save($count, [['product' => $a, 'counted_quantity' => '2'], ['product' => $b, 'counted_quantity' => '11']])->assertOk();
        // Counted 2 of 10 (-8), then 5 more were sold: 5 - 8 would be negative.
        $this->sell($a, '5.000');
        $this->complete($count)->assertUnprocessable()->assertJsonPath('errors.lines.0', 'Item A1: Insufficient available stock for Item A1.');
        $this->assertSame(['5.000', '300.0000'], $this->stock($a));
        $this->assertSame(['10.000', '600.0000'], $this->stock($b));
        $this->assertSame(0, DB::table('inventory_movements')->where('source_type', 'stock_count')->count());
    }

    public function test_lines_paginate_and_filter_by_category_including_children(): void
    {
        $tools = $this->category('Tools');
        $hand = $this->category('Hand tools', $tools);
        $p1 = $this->product('T1', category: $tools);
        $p2 = $this->product('T2', category: $hand);
        $this->product('X1');
        $count = $this->start()->assertCreated()->json('public_id');
        $this->getJson(self::API."/$count/lines?per_page=2")->assertOk()->assertJsonPath('total', 3)->assertJsonPath('per_page', 2)->assertJsonPath('last_page', 2)->assertJsonCount(2, 'data');
        $this->getJson(self::API."/$count/lines?per_page=501")->assertUnprocessable();
        $this->assertSame([$p1, $p2], array_keys($this->lines($count, "?category=$tools")));
        $this->assertSame([$p2], array_keys($this->lines($count, "?category=$hand")));
        $this->getJson(self::API."/$count/lines?search=".urlencode('%'))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_blind_count_hides_system_quantities_from_counters_only(): void
    {
        $p = $this->product('P1');
        $count = $this->start(['blind' => true])->assertCreated()->assertJsonPath('blind', true)->json('public_id');
        $counter = $this->staff(['inventory.count', 'products.view_cost']);
        $this->actAs($counter);
        $this->getJson(self::API."/$count")->assertOk()->assertJsonPath('can.see_expected', false)->assertJsonPath('summary', ['total' => 1, 'counted' => 0, 'uncounted' => 1]);
        $this->save($count, [['product' => $p, 'counted_quantity' => '7']])->assertOk()
            ->assertJsonPath('lines.0.counted_quantity', '7.000')->assertJsonPath('lines.0.expected_quantity', null)->assertJsonPath('lines.0.current_quantity', null)
            ->assertJsonPath('lines.0.variance_quantity', null)->assertJsonPath('lines.0.variance_value', null);
        $this->getJson(self::API."/$count/lines")->assertOk()->assertJsonPath('data.0.expected_quantity', null)->assertJsonPath('data.0.counted_quantity', '7.000');
        $this->getJson(self::API."/$count/lines?filter=variance")->assertForbidden();
        $this->getJson(self::API."/$count/lookup?code=P1")->assertOk()->assertJsonPath('line.expected_quantity', null)->assertJsonPath('line.counted_quantity', '7.000');

        $this->actAs($this->owner);
        $this->getJson(self::API."/$count")->assertOk()->assertJsonPath('can.see_expected', true)->assertJsonPath('summary.shortage_quantity', '-3.000');
        $this->getJson(self::API."/$count/lines?filter=variance")->assertOk()->assertJsonPath('data.0.expected_quantity', '10.000')->assertJsonPath('data.0.variance_quantity', '-3.000');
    }

    public function test_cost_fields_require_view_cost(): void
    {
        $p = $this->product('P1');
        $count = $this->start()->assertCreated()->json('public_id');
        $this->actAs($this->staff(['inventory.count']));
        $this->save($count, [['product' => $p, 'counted_quantity' => '8']])->assertOk()
            ->assertJsonPath('lines.0.variance_quantity', '-2.000')->assertJsonPath('lines.0.unit_cost', null)->assertJsonPath('lines.0.variance_value', null);
        $this->getJson(self::API."/$count")->assertOk()->assertJsonPath('summary.shortage_quantity', '-2.000')
            ->assertJsonPath('summary.shortage_value', null)->assertJsonPath('summary.surplus_value', null)->assertJsonPath('summary.net_value', null);
        $this->actAs($this->staff(['inventory.adjust']));
        $this->complete($count)->assertOk()->assertJsonPath('summary.net_value', null)->assertJsonPath('summary.shortage_quantity', '-2.000');
        $this->actAs($this->owner);
        $this->getJson(self::API."/$count")->assertOk()->assertJsonPath('summary.net_value', '-120.0000');
    }

    public function test_products_can_be_added_during_count_with_validation(): void
    {
        $a = $this->product('A1');
        $weighted = $this->product('W1', 'weighted', '2.500', barcodes: ['8964000000017']);
        $service = $this->product('SRV', 'service', null);
        $count = $this->start(['scope' => 'products', 'products' => [$a]])->assertCreated()->json('public_id');
        $this->getJson(self::API."/$count/lookup?code=8964000000017")->assertOk()->assertJsonPath('line', null)->assertJsonPath('product.public_id', $weighted)->assertJsonPath('product.track_stock', true);
        $this->getJson(self::API."/$count/lookup?code=a1")->assertOk()->assertJsonPath('line.product.public_id', $a)->assertJsonPath('product.sku', 'A1');
        $this->getJson(self::API."/$count/lookup?code=nothing")->assertOk()->assertExactJson(['line' => null, 'product' => null]);
        $this->save($count, [['product' => $weighted, 'counted_quantity' => '2.125']])->assertOk()
            ->assertJsonPath('lines.0.product.barcode', '8964000000017')->assertJsonPath('lines.0.expected_quantity', '2.500')->assertJsonPath('progress', ['total' => 2, 'counted' => 1]);
        $this->save($count, [['product' => $service, 'counted_quantity' => '1']])->assertUnprocessable()->assertJsonValidationErrors('lines.0.product');
        $this->save($count, [['product' => $a, 'counted_quantity' => '1.5']])->assertUnprocessable()->assertJsonValidationErrors('lines.0.counted_quantity');
        $this->save($count, [['product' => $a, 'counted_quantity' => '-1']])->assertUnprocessable()->assertJsonValidationErrors('lines.0.counted_quantity');
        $this->save($count, [['product' => $a, 'counted_quantity' => '1'], ['product' => $a, 'counted_quantity' => '2']])->assertUnprocessable()->assertJsonValidationErrors('lines.1.product');
        $this->save($count, [['product' => (string) Str::uuid(), 'counted_quantity' => '1']])->assertUnprocessable()->assertJsonValidationErrors('lines.0.product');
        // A failed batch saves nothing.
        $this->save($count, [['product' => $a, 'counted_quantity' => '4'], ['product' => $service, 'counted_quantity' => '1']])->assertUnprocessable();
        $this->assertNull(DB::table('stock_count_lines')->where('product_id', DB::table('products')->where('public_id', $a)->value('id'))->value('counted_quantity'));
        $this->assertSame([$a, $weighted], array_keys($this->lines($count, '?search=item')));
        $this->assertSame([$weighted], array_keys($this->lines($count, '?search=89640')));
        $this->assertSame([$weighted], array_keys($this->lines($count, '?filter=counted')));
    }

    public function test_closed_counts_are_immutable_in_the_app_and_the_database(): void
    {
        $p = $this->product('P1');
        $count = $this->start()->assertCreated()->json('public_id');
        $this->save($count, [['product' => $p, 'counted_quantity' => '9']])->assertOk();
        $this->complete($count)->assertOk();
        $this->save($count, [['product' => $p, 'counted_quantity' => '5']])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson(self::API."/$count/cancel", ['reason' => 'Too late'])->assertUnprocessable();
        $id = DB::table('stock_counts')->where('public_id', $count)->value('id');
        foreach ([
            fn () => DB::table('stock_counts')->where('id', $id)->update(['note' => 'tamper']),
            fn () => DB::table('stock_counts')->where('id', $id)->delete(),
            fn () => DB::table('stock_count_lines')->where('stock_count_id', $id)->update(['counted_quantity' => '1']),
            fn () => DB::table('stock_count_lines')->where('stock_count_id', $id)->delete(),
        ] as $tamper) {
            try {
                $tamper();
                $this->fail('Tampering with a closed stock count must fail.');
            } catch (QueryException $e) {
                $this->assertMatchesRegularExpression('/immutable|cannot be deleted/', $e->getMessage());
            }
        }

        $other = $this->start()->assertCreated()->json('public_id');
        $this->postJson(self::API."/$other/cancel", ['reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson(self::API."/$other/cancel", ['reason' => 'Shop closed'])->assertOk()->assertJsonPath('cancelled_by', 'Owner Person');
        $this->postJson(self::API."/$other/cancel", ['reason' => 'Again'])->assertUnprocessable();
        $this->complete($other)->assertUnprocessable();
        $this->save($other, [['product' => $p, 'counted_quantity' => '1']])->assertUnprocessable();
        $this->expectException(QueryException::class);
        DB::table('stock_counts')->where('public_id', $other)->update(['status' => 'in_progress']);
    }
}
