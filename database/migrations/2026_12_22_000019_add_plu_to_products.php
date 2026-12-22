<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PLU (price look-up number, 1-99999) for weighted products. It is embedded in scale-style
 * price/weight barcodes (`22` + PLU + grams + check digit) printed on pre-packed khula maal, so
 * the cashier can resolve such a scan offline. Unique per business. Purely additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->unsignedInteger('plu')->nullable()->after('sku');
            $t->unique(['tenant_id', 'plu']);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->dropUnique(['tenant_id', 'plu']);
            $t->dropColumn('plu');
        });
    }
};
