<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Product variants (model / colour / storage), "variant products" like Shopify / Lightspeed.
 *
 * A `product_groups` row (e.g. "Samsung Galaxy A15") defines 1-3 options with their values; every
 * combination that exists is an ordinary `products` row (own SKU, barcodes, prices, stock, serials)
 * linked by `group_id` with its `variant_values` ({"Colour":"Black","Storage":"128GB"}).
 * `variant_key` is the normalized combination ("colour=black|storage=128gb") and is unique per
 * group; it stays NULL for products outside a group, so the unique index does not affect them.
 * Variants are archived (deactivated), never deleted. Purely additive: existing products keep
 * `group_id` NULL and behave exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_groups', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->uuid('public_id')->unique();
            $t->string('name', 180);
            $t->string('brand', 100)->nullable();
            $t->unsignedBigInteger('category_id')->nullable();
            // [{"name":"Colour","values":["Black","Blue"]}, ...] in display order.
            $t->json('options');
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('created_by')->constrained('users');
            $t->uuid('idempotency_key');
            $t->string('payload_hash', 64);
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['tenant_id', 'id']);
            $t->unique(['tenant_id', 'idempotency_key']);
            $t->index(['tenant_id', 'name']);
            $t->foreign('tenant_id')->references('id')->on('tenants');
            $t->foreign(['tenant_id', 'category_id'])->references(['tenant_id', 'id'])->on('product_categories');
        });
        Schema::table('products', function (Blueprint $t) {
            $t->unsignedBigInteger('group_id')->nullable()->after('category_id');
            $t->json('variant_values')->nullable()->after('group_id');
            $t->string('variant_key', 255)->nullable()->after('variant_values');
            $t->index(['tenant_id', 'group_id']);
            $t->unique(['tenant_id', 'group_id', 'variant_key']);
            $t->foreign(['tenant_id', 'group_id'])->references(['tenant_id', 'id'])->on('product_groups');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->dropForeign(['tenant_id', 'group_id']);
            $t->dropUnique(['tenant_id', 'group_id', 'variant_key']);
            $t->dropIndex(['tenant_id', 'group_id']);
            $t->dropColumn(['group_id', 'variant_values', 'variant_key']);
        });
        Schema::dropIfExists('product_groups');
    }
};
