<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Receipt header snapshot per sale, so a reprint shows the receipt exactly as issued.
 * Purely additive: adding a nullable column does not fire the UPDATE immutability triggers
 * on sales (same as sale_returns.credit_amount in 000014). The value is written in the
 * finalize INSERT and never updated; older sales keep NULL and fall back to current settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sales', 'receipt_header')) {
            // JSON on MySQL/MariaDB/PostgreSQL; Laravel maps it to TEXT on SQLite.
            Schema::table('sales', fn (Blueprint $t) => $t->json('receipt_header')->nullable());
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('sales', 'receipt_header')) {
            return;
        }
        if (DB::getDriverName() === 'sqlite') {
            // Laravel 10 needs doctrine/dbal (not installed) for SQLite dropColumn, and its table
            // rebuild would lose the immutability triggers. SQLite >= 3.35 drops the column natively.
            DB::statement('ALTER TABLE sales DROP COLUMN receipt_header');
        } else {
            Schema::table('sales', fn (Blueprint $t) => $t->dropColumn('receipt_header'));
        }
    }
};
