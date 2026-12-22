<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Suppliers and purchasing (kharidari). Purely additive: a supplier directory with a cached
 * payable balance, an append-only signed supplier ledger, editable purchase orders and
 * append-only goods receipts. Catalog rows (permissions, Free entitlements, the purchases
 * dependency on suppliers) are written idempotently so existing databases gain them without
 * a reseed; on a fresh install the seeder writes the same rows.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'suppliers.view' => ['View suppliers', 'Read the supplier directory and pick a supplier on purchase orders and goods receipts.'],
        'suppliers.manage' => ['Manage suppliers', 'Create and edit supplier records.'],
        'purchases.pay' => ['Pay suppliers', 'View supplier statements and record supplier payments, opening balances and adjustments.'],
        'purchases.create' => ['Create purchase orders', 'Create, edit, place and cancel purchase orders.'],
        'purchases.receive' => ['Receive goods', 'Record goods receipts that add stock and supplier payables.'],
    ];

    private const IMMUTABLE = ['supplier_ledger' => 'Supplier ledger history is immutable', 'goods_receipts' => 'Goods receipt history is immutable', 'goods_receipt_lines' => 'Goods receipt history is immutable'];

    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained();
            $t->uuid('public_id')->unique();
            $t->string('name', 150);
            $t->string('phone', 40)->nullable();
            $t->string('email', 254)->nullable();
            $t->string('address', 255)->nullable();
            $t->text('notes')->nullable();
            // Cached running total of supplier_ledger (positive = we owe the supplier).
            $t->decimal('balance', 14, 2)->default(0);
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['tenant_id', 'id']);
            $t->index(['tenant_id', 'phone']);
            $t->index(['tenant_id', 'name']);
        });
        Schema::create('purchase_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained();
            $t->uuid('public_id')->unique();
            $t->string('number', 60);
            $t->unsignedBigInteger('supplier_id');
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('warehouse_id');
            $t->string('status', 30)->default('draft');
            $t->string('reference', 120)->nullable();
            $t->date('expected_date')->nullable();
            $t->string('note', 1000)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('created_by')->constrained('users');
            $t->uuid('idempotency_key');
            $t->string('payload_hash', 64);
            $t->string('cancel_reason', 500)->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'id']);
            $t->unique(['tenant_id', 'number']);
            $t->unique(['tenant_id', 'idempotency_key']);
            $t->index(['tenant_id', 'status', 'id']);
            $t->index(['tenant_id', 'supplier_id', 'id']);
            $t->foreign(['tenant_id', 'supplier_id'])->references(['tenant_id', 'id'])->on('suppliers');
            $t->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches');
            $t->foreign(['tenant_id', 'branch_id', 'warehouse_id'])->references(['tenant_id', 'branch_id', 'id'])->on('warehouses');
        });
        Schema::create('purchase_order_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->uuid('public_id')->unique();
            $t->unsignedBigInteger('purchase_order_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedSmallInteger('position')->default(0);
            $t->decimal('quantity_ordered', 16, 3);
            $t->decimal('unit_cost', 18, 4);
            // Cache maintained by goods receipts (like stock_balances); the receipts are the history.
            $t->decimal('quantity_received', 16, 3)->default(0);
            $t->unique(['tenant_id', 'id']);
            $t->index(['tenant_id', 'purchase_order_id']);
            $t->foreign(['tenant_id', 'purchase_order_id'])->references(['tenant_id', 'id'])->on('purchase_orders');
            $t->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products');
        });
        Schema::create('goods_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained();
            $t->uuid('public_id')->unique();
            $t->string('number', 60);
            $t->unsignedBigInteger('supplier_id');
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('warehouse_id');
            $t->unsignedBigInteger('purchase_order_id')->nullable();
            $t->string('supplier_invoice_reference', 120)->nullable();
            $t->date('supplier_invoice_date')->nullable();
            $t->string('note', 1000)->nullable();
            $t->foreignId('received_by')->constrained('users');
            $t->uuid('idempotency_key');
            $t->string('payload_hash', 64);
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['tenant_id', 'id']);
            $t->unique(['tenant_id', 'number']);
            $t->unique(['tenant_id', 'idempotency_key']);
            $t->index(['tenant_id', 'supplier_id', 'id']);
            $t->index(['tenant_id', 'purchase_order_id']);
            $t->index(['tenant_id', 'branch_id', 'id']);
            $t->foreign(['tenant_id', 'supplier_id'])->references(['tenant_id', 'id'])->on('suppliers');
            $t->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches');
            $t->foreign(['tenant_id', 'branch_id', 'warehouse_id'])->references(['tenant_id', 'branch_id', 'id'])->on('warehouses');
            $t->foreign(['tenant_id', 'purchase_order_id'])->references(['tenant_id', 'id'])->on('purchase_orders');
        });
        Schema::create('goods_receipt_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('goods_receipt_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('purchase_order_line_id')->nullable();
            $t->unsignedSmallInteger('position')->default(0);
            $t->decimal('quantity', 16, 3);
            $t->decimal('unit_cost', 18, 4);
            $t->decimal('line_total', 14, 2);
            $t->index(['tenant_id', 'goods_receipt_id']);
            $t->index(['tenant_id', 'product_id', 'goods_receipt_id'], 'goods_receipt_lines_product_history');
            $t->foreign(['tenant_id', 'goods_receipt_id'])->references(['tenant_id', 'id'])->on('goods_receipts');
            $t->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products');
            $t->foreign(['tenant_id', 'purchase_order_line_id'])->references(['tenant_id', 'id'])->on('purchase_order_lines');
        });
        Schema::create('supplier_ledger', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained();
            $t->uuid('public_id')->unique();
            $t->unsignedBigInteger('supplier_id');
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->unsignedBigInteger('shift_id')->nullable();
            $t->string('type', 30);
            $t->decimal('amount', 14, 2);
            $t->decimal('balance_after', 14, 2);
            $t->string('method', 30)->nullable();
            $t->string('reference', 120)->nullable();
            $t->unsignedBigInteger('goods_receipt_id')->nullable();
            $t->string('note', 500)->nullable();
            $t->foreignId('actor_id')->constrained('users');
            $t->uuid('idempotency_key');
            $t->string('payload_hash', 64);
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['tenant_id', 'idempotency_key']);
            $t->index(['tenant_id', 'supplier_id', 'id'], 'supplier_ledger_statement');
            $t->index(['tenant_id', 'branch_id', 'created_at'], 'supplier_ledger_branch_window');
            $t->index(['tenant_id', 'goods_receipt_id'], 'supplier_ledger_goods_receipt');
            $t->foreign(['tenant_id', 'supplier_id'])->references(['tenant_id', 'id'])->on('suppliers');
            $t->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches');
            $t->foreign(['tenant_id', 'branch_id', 'shift_id'])->references(['tenant_id', 'branch_id', 'id'])->on('register_shifts');
            $t->foreign(['tenant_id', 'goods_receipt_id'])->references(['tenant_id', 'id'])->on('goods_receipts');
        });
        foreach (self::IMMUTABLE as $table => $message) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                $name = $table.'_immutable_'.strtolower($operation);
                if (DB::getDriverName() === 'sqlite') {
                    DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON $table BEGIN SELECT RAISE(ABORT, '$message'); END");
                } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                    DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$message'");
                }
            }
        }
        foreach (self::PERMISSIONS as $key => [$name, $description]) {
            DB::table('permissions')->insertOrIgnore(['key' => $key, 'module' => explode('.', $key)[0], 'name' => $name, 'description' => $description]);
        }
        // Purchasing now needs the supplier directory. On a fresh install the features do not exist
        // yet; the seeder creates purchases with these dependencies.
        $purchases = DB::table('features')->where('key', 'purchases')->first();
        if ($purchases && json_decode($purchases->dependencies, true) !== ['inventory', 'suppliers']) {
            DB::table('features')->where('id', $purchases->id)->update(['dependencies' => json_encode(['inventory', 'suppliers'])]);
        }
        // Standard and Premium already include both; Free gains them. The plan may be re-gated from the admin screen.
        $free = DB::table('plans')->where('key', 'free')->value('id');
        if ($free) {
            foreach (DB::table('features')->whereIn('key', ['suppliers', 'purchases'])->pluck('id') as $feature) {
                DB::table('feature_entitlements')->insertOrIgnore(['plan_id' => $free, 'feature_id' => $feature]);
            }
        }
    }

    public function down(): void
    {
        $free = DB::table('plans')->where('key', 'free')->value('id');
        if ($free) {
            DB::table('feature_entitlements')->where('plan_id', $free)->whereIn('feature_id', DB::table('features')->whereIn('key', ['suppliers', 'purchases'])->select('id'))->delete();
        }
        $purchases = DB::table('features')->where('key', 'purchases')->first();
        if ($purchases && json_decode($purchases->dependencies, true) === ['inventory', 'suppliers']) {
            DB::table('features')->where('id', $purchases->id)->update(['dependencies' => json_encode(['inventory'])]);
        }
        // Role grants cascade with the permission rows.
        DB::table('permissions')->whereIn('key', array_keys(self::PERMISSIONS))->delete();
        // Dropping the tables drops their immutability triggers too.
        foreach (['supplier_ledger', 'goods_receipt_lines', 'goods_receipts', 'purchase_order_lines', 'purchase_orders', 'suppliers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
