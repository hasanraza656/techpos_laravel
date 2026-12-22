<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Basic expiry tracking. Products opt in with `track_expiry`; stock coming in (goods receipts,
 * positive adjustments, or a manual record for stock already on the shelf) may carry an expiry
 * date, stored as an append-only expiry lot. Sales do not consume lots: what is left of each lot
 * is derived first-expired-first-out from the warehouse's current on-hand quantity (see
 * App\Domain\Operations\ExpiryLots). Lots are immutable at the database level. Purely additive.
 */
return new class extends Migration
{
    private const TRIGGERS = [
        'stock_expiry_lots_update' => ['UPDATE', 'Stock expiry lots are immutable'],
        'stock_expiry_lots_delete' => ['DELETE', 'Stock expiry lots cannot be deleted'],
    ];

    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->boolean('track_expiry')->default(false)->after('track_stock');
        });
        Schema::create('stock_expiry_lots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained();
            $t->uuid('public_id')->unique();
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('warehouse_id');
            $t->unsignedBigInteger('product_id');
            $t->date('expiry_date');
            $t->decimal('quantity', 16, 3);
            // goods_receipt | adjustment | manual
            $t->string('source_type', 40);
            // Goods receipt public id, or the adjustment / manual idempotency key.
            $t->uuid('source_id')->nullable();
            $t->string('note', 255)->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->timestamp('created_at')->nullable();
            $t->unique(['tenant_id', 'id']);
            // One lot per product per source (a goods receipt has one line per product); also the
            // race guard for idempotent manual records.
            $t->unique(['tenant_id', 'source_type', 'source_id', 'product_id'], 'stock_expiry_lots_source_unique');
            $t->index(['tenant_id', 'warehouse_id', 'product_id', 'expiry_date'], 'stock_expiry_lots_lookup_index');
            $t->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches');
            $t->foreign(['tenant_id', 'branch_id', 'warehouse_id'])->references(['tenant_id', 'branch_id', 'id'])->on('warehouses');
            $t->foreign(['tenant_id', 'product_id'])->references(['tenant_id', 'id'])->on('products');
        });
        if (DB::getDriverName() === 'sqlite') {
            // SQLite cannot add CHECK constraints through the schema builder; enforce quantity > 0 with a trigger.
            DB::unprepared("CREATE TRIGGER stock_expiry_lots_positive BEFORE INSERT ON stock_expiry_lots FOR EACH ROW WHEN NEW.quantity <= 0 BEGIN SELECT RAISE(ABORT, 'Expiry lot quantity must be positive'); END");
        } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared("CREATE TRIGGER stock_expiry_lots_positive BEFORE INSERT ON stock_expiry_lots FOR EACH ROW BEGIN IF NEW.quantity <= 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Expiry lot quantity must be positive'; END IF; END");
        }
        foreach (self::TRIGGERS as $name => [$operation, $message]) {
            if (DB::getDriverName() === 'sqlite') {
                DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON stock_expiry_lots FOR EACH ROW BEGIN SELECT RAISE(ABORT, '$message'); END");
            } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON stock_expiry_lots FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$message'");
            }
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['sqlite', 'mysql', 'mariadb'], true)) {
            foreach (['stock_expiry_lots_positive', ...array_keys(self::TRIGGERS)] as $name) {
                DB::unprepared("DROP TRIGGER IF EXISTS $name");
            }
        }
        Schema::dropIfExists('stock_expiry_lots');
        Schema::table('products', function (Blueprint $t) {
            $t->dropColumn('track_expiry');
        });
    }
};
