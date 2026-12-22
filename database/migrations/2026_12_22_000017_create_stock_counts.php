<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock counts (physical inventory count, "stock ginti"). A count snapshots the expected stock of
 * each line when it is first counted and, on completion, posts one `count` movement per product
 * with a difference through the stock ledger. Closed counts and applied lines are immutable at the
 * database level. Purely additive; the new permission is written idempotently and granted to every
 * existing role that can already adjust inventory, so current managers keep the same reach.
 */
return new class extends Migration
{
    private const PERMISSION = 'inventory.count';

    private const TRIGGERS = [
        'stock_counts_closed_update' => ['UPDATE', 'stock_counts', "OLD.status IN ('completed', 'cancelled')", 'Closed stock counts are immutable'],
        'stock_counts_closed_delete' => ['DELETE', 'stock_counts', "OLD.status IN ('completed', 'cancelled')", 'Closed stock counts are immutable'],
        'stock_count_lines_applied_update' => ['UPDATE', 'stock_count_lines', 'OLD.applied_at IS NOT NULL', 'Applied stock count lines are immutable'],
        'stock_count_lines_delete' => ['DELETE', 'stock_count_lines', null, 'Stock count lines cannot be deleted'],
    ];

    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained();
            $t->uuid('public_id')->unique();
            $t->string('number', 60);
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('warehouse_id');
            $t->string('scope', 20);
            $t->unsignedBigInteger('category_id')->nullable();
            $t->boolean('blind')->default(false);
            $t->string('note', 1000)->nullable();
            $t->string('status', 20)->default('in_progress');
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('completed_by')->nullable()->constrained('users');
            $t->foreignId('cancelled_by')->nullable()->constrained('users');
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->string('cancel_reason', 500)->nullable();
            $t->string('completion_note', 1000)->nullable();
            $t->uuid('completion_key')->nullable();
            // Frozen totals written at completion; hiding (cost, blind) happens on read.
            $t->json('summary')->nullable();
            $t->uuid('idempotency_key');
            $t->string('payload_hash', 64);
            $t->timestamps();
            $t->unique(['tenant_id', 'id']);
            $t->unique(['tenant_id', 'number']);
            $t->unique(['tenant_id', 'idempotency_key']);
            $t->index(['tenant_id', 'warehouse_id', 'status']);
            $t->index(['tenant_id', 'status', 'id']);
            $t->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches');
            $t->foreign(['tenant_id', 'branch_id', 'warehouse_id'])->references(['tenant_id', 'branch_id', 'id'])->on('warehouses');
            $t->foreign(['tenant_id', 'category_id'])->references(['tenant_id', 'id'])->on('product_categories');
        });
        Schema::create('stock_count_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('stock_count_id');
            $t->unsignedBigInteger('product_id');
            // Warehouse stock at the moment the line was first counted (null while uncounted).
            $t->decimal('expected_quantity', 16, 3)->nullable();
            $t->decimal('counted_quantity', 16, 3)->nullable();
            $t->foreignId('counted_by')->nullable()->constrained('users');
            $t->timestamp('counted_at')->nullable();
            // Filled at completion only, for counted lines.
            $t->decimal('variance_quantity', 16, 3)->nullable();
            $t->decimal('unit_cost', 18, 4)->nullable();
            $t->decimal('variance_value', 18, 4)->nullable();
            $t->string('note', 255)->nullable();
            $t->timestamp('applied_at')->nullable();
            $t->timestamps();
            $t->unique(['stock_count_id', 'product_id']);
            $t->index(['stock_count_id', 'counted_at']);
            $t->index(['tenant_id', 'product_id']);
            $t->foreign(['tenant_id', 'stock_count_id'])->references(['tenant_id', 'id'])->on('stock_counts');
            $t->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products');
        });
        foreach (self::TRIGGERS as $name => [$operation, $table, $when, $message]) {
            if (DB::getDriverName() === 'sqlite') {
                DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON $table FOR EACH ROW".($when ? " WHEN $when" : '')." BEGIN SELECT RAISE(ABORT, '$message'); END");
            } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                $signal = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$message'";
                DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON $table FOR EACH ROW ".($when ? "BEGIN IF $when THEN $signal; END IF; END" : $signal));
            }
        }
        DB::table('permissions')->insertOrIgnore(['key' => self::PERMISSION, 'module' => 'inventory', 'name' => 'Count stock', 'description' => 'Enter counted quantities on stock counts. Starting, completing and cancelling a count needs Adjust inventory.']);
        // Existing roles that can adjust inventory may also count it (idempotent; the pair is the primary key).
        $count = DB::table('permissions')->where('key', self::PERMISSION)->value('id');
        $adjust = DB::table('permissions')->where('key', 'inventory.adjust')->value('id');
        if ($count && $adjust) {
            foreach (DB::table('role_permissions')->where('permission_id', $adjust)->pluck('role_id') as $role) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $count]);
            }
        }
    }

    public function down(): void
    {
        $permission = DB::table('permissions')->where('key', self::PERMISSION)->value('id');
        if ($permission) {
            DB::table('role_permissions')->where('permission_id', $permission)->delete();
            DB::table('permissions')->where('id', $permission)->delete();
        }
        if (in_array(DB::getDriverName(), ['sqlite', 'mysql', 'mariadb'], true)) {
            foreach (array_keys(self::TRIGGERS) as $name) {
                DB::unprepared("DROP TRIGGER IF EXISTS $name");
            }
        }
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');
    }
};
