<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Refund methods and exchanges.
 *
 * `sale_return_refunds` records how each return was paid back: cash (from the shift drawer), card,
 * bank_transfer, wallet (JazzCash / Easypaisa), credit (khata / store credit) or exchange (value
 * applied to the linked new sale). Returns made before this table existed have no rows; their cash
 * part stays `total - credit_amount` (sale_returns.credit_amount keeps holding the credit total).
 *
 * `exchanges` links the return and the new sale created together by one exchange call; the new
 * sale carries an `exchange_credit` tender equal to the value applied from the return.
 * Both tables are append-only. Purely additive.
 */
return new class extends Migration
{
    private const TRIGGERS = [
        'sale_return_refunds_update' => ['sale_return_refunds', 'UPDATE', 'Finalized history is immutable'],
        'sale_return_refunds_delete' => ['sale_return_refunds', 'DELETE', 'Finalized history is immutable'],
        'exchanges_update' => ['exchanges', 'UPDATE', 'Finalized history is immutable'],
        'exchanges_delete' => ['exchanges', 'DELETE', 'Finalized history is immutable'],
    ];

    public function up(): void
    {
        Schema::create('sale_return_refunds', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('return_id');
            // cash | card | bank_transfer | wallet | credit | exchange
            $t->string('method', 20);
            $t->decimal('amount', 14, 2);
            $t->string('reference', 120)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['tenant_id', 'return_id']);
            $t->foreign(['tenant_id', 'return_id'])->references(['tenant_id', 'id'])->on('sale_returns');
        });
        Schema::create('exchanges', function (Blueprint $t) {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('return_id');
            $t->unsignedBigInteger('sale_id');
            $t->foreignId('user_id')->constrained();
            $t->string('payload_hash', 64);
            $t->decimal('return_value', 14, 2);
            $t->decimal('new_total', 14, 2);
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['tenant_id', 'return_id']);
            $t->unique(['tenant_id', 'sale_id']);
            $t->index(['tenant_id', 'branch_id', 'created_at']);
            $t->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches');
            $t->foreign(['tenant_id', 'return_id'])->references(['tenant_id', 'id'])->on('sale_returns');
            $t->foreign(['tenant_id', 'sale_id'])->references(['tenant_id', 'id'])->on('sales');
        });
        foreach (self::TRIGGERS as $name => [$table, $operation, $message]) {
            if (DB::getDriverName() === 'sqlite') {
                DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON $table FOR EACH ROW BEGIN SELECT RAISE(ABORT, '$message'); END");
            } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::unprepared("CREATE TRIGGER $name BEFORE $operation ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$message'");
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
        Schema::dropIfExists('exchanges');
        Schema::dropIfExists('sale_return_refunds');
    }
};
