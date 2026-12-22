<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * IMEI / serial-number tracking and warranty (electronics stores).
 *
 * Products opt in with `serial_tracking` (none | serial | imei; whole-unit stock products only)
 * and may carry a warranty (`warranty_months`, `warranty_note`). Every unit of a serialized product
 * is a `product_serials` row; for each warehouse the number of `in_stock` serials equals the stock
 * balance (kept by App\Domain\Operations\SerialNumbers inside the same transactions that move stock).
 * Serial rows are mutable (their status changes); every change is written to the append-only
 * `product_serial_events`. Sale lines snapshot the warranty at sale time; the new sale line columns
 * are nullable, so adding them does not touch existing (immutable) rows. Purely additive.
 */
return new class extends Migration
{
    private const TRIGGERS = [
        'product_serial_events_update' => ['UPDATE', 'Serial number history is immutable'],
        'product_serial_events_delete' => ['DELETE', 'Serial number history cannot be deleted'],
    ];

    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->string('serial_tracking', 10)->default('none')->after('track_expiry');
            $t->unsignedSmallInteger('warranty_months')->nullable()->after('serial_tracking');
            $t->string('warranty_note', 120)->nullable()->after('warranty_months');
        });
        Schema::table('sale_lines', function (Blueprint $t) {
            $t->unsignedSmallInteger('warranty_months')->nullable();
            $t->string('warranty_note', 120)->nullable();
            $t->date('warranty_ends_at')->nullable();
        });
        Schema::create('product_serials', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->uuid('public_id')->unique();
            $t->unsignedBigInteger('product_id');
            // Normalized: trimmed and upper-cased (serial mode) or digits only (IMEI mode).
            $t->string('serial', 60);
            // in_stock | sold | written_off
            $t->string('status', 20);
            // Current location while in stock; the last location otherwise.
            $t->unsignedBigInteger('warehouse_id')->nullable();
            $t->unsignedBigInteger('branch_id')->nullable();
            // The sale that currently owns the unit (status sold); cleared when it comes back.
            $t->unsignedBigInteger('sale_id')->nullable();
            $t->unsignedBigInteger('sale_line_id')->nullable();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->timestamp('sold_at')->nullable();
            $t->date('warranty_ends_at')->nullable();
            $t->timestamp('received_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'id']);
            $t->unique(['tenant_id', 'product_id', 'serial']);
            $t->index(['tenant_id', 'serial']);
            $t->index(['tenant_id', 'status', 'warehouse_id', 'product_id'], 'product_serials_stock_index');
            $t->index(['tenant_id', 'sale_line_id']);
            $t->foreign('tenant_id')->references('id')->on('tenants');
            $t->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products');
            $t->foreign(['tenant_id', 'branch_id', 'warehouse_id'])->references(['tenant_id', 'branch_id', 'id'])->on('warehouses');
            $t->foreign(['tenant_id', 'sale_id'])->references(['tenant_id', 'id'])->on('sales');
            $t->foreign(['tenant_id', 'sale_line_id'])->references(['tenant_id', 'id'])->on('sale_lines');
            $t->foreign(['tenant_id', 'customer_id'])->references(['tenant_id', 'id'])->on('customers');
        });
        Schema::create('product_serial_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('product_serial_id');
            // received | sold | returned | written_off
            $t->string('type', 20);
            // goods_receipt | adjustment | sale | sale_return
            $t->string('source_type', 40);
            // Goods receipt / sale / return public id, or the adjustment idempotency key.
            $t->uuid('source_id')->nullable();
            $t->unsignedBigInteger('warehouse_id')->nullable();
            $t->foreignId('user_id')->constrained();
            $t->string('note', 255)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['tenant_id', 'product_serial_id', 'id']);
            $t->index(['tenant_id', 'source_type', 'source_id']);
            $t->foreign('tenant_id')->references('id')->on('tenants');
            $t->foreign(['tenant_id', 'product_serial_id'])->references(['tenant_id', 'id'])->on('product_serials');
        });
        foreach (self::TRIGGERS as $name => [$operation, $message]) {
            if (DB::getDriverName() === 'sqlite') {
                DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON product_serial_events FOR EACH ROW BEGIN SELECT RAISE(ABORT, '$message'); END");
            } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON product_serial_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$message'");
            }
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['sqlite', 'mysql', 'mariadb'], true)) {
            foreach (array_keys(self::TRIGGERS) as $name) {
                DB::unprepared("DROP TRIGGER IF EXISTS $name");
            }
        }
        Schema::dropIfExists('product_serial_events');
        Schema::dropIfExists('product_serials');
        Schema::table('sale_lines', function (Blueprint $t) {
            $t->dropColumn(['warranty_months', 'warranty_note', 'warranty_ends_at']);
        });
        Schema::table('products', function (Blueprint $t) {
            $t->dropColumn(['serial_tracking', 'warranty_months', 'warranty_note']);
        });
    }
};
