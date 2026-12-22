<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-branch phone number. Receipts print it instead of the business phone when set (the same
 * way the branch address already wins). Sales snapshot their receipt header, so issued
 * receipts keep the phone they were printed with.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('branches', 'phone')) {
            Schema::table('branches', fn (Blueprint $t) => $t->string('phone', 30)->nullable()->after('address'));
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('branches', 'phone')) {
            return;
        }
        if (DB::getDriverName() === 'sqlite') {
            // Laravel 10 needs doctrine/dbal (not installed) for SQLite dropColumn; SQLite >= 3.35
            // drops the column natively.
            DB::statement('ALTER TABLE branches DROP COLUMN phone');
        } else {
            Schema::table('branches', fn (Blueprint $t) => $t->dropColumn('phone'));
        }
    }
};
