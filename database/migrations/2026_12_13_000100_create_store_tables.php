<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Toko online, tahap 1 (Prompt AA, 30-11-2026). Only new tables and new nullable/defaulted columns, so nothing an
 * agency already has changes: every store starts switched off, every product starts hidden from the store and with
 * no stock count (unlimited), which is how products behave today.
 *
 * - stores: one per agency, the switch (enabled, off), the default subdomain and the agency's own domain, the brand
 *   (logo, colours, texts) and the static pages, and the page-cache version.
 * - properties: store_visible, slug, store_description, stock (null = unlimited).
 * - product_variants: name, own price/compare price (null = the product's), stock (null = unlimited).
 * - product_images: a large and a small picture, made smaller on upload.
 * - store_orders: one row per checkout, with the totals the server worked out.
 * - stock_reservations / stock_movements: what an order holds, and every change of a stock count.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('subdomain', 63)->nullable()->unique();
            $table->string('domain', 253)->nullable()->unique();
            $table->json('settings')->nullable();
            $table->json('pages')->nullable();
            $table->unsignedInteger('cache_version')->default(1);
            $table->timestamps();
        });

        Schema::table('properties', function (Blueprint $table) {
            $table->boolean('store_visible')->default(false);
            $table->string('slug', 120)->nullable();
            $table->text('store_description')->nullable();
            $table->integer('stock')->nullable();
            $table->boolean('store_featured')->default(false);
            $table->unique(['tenant_id', 'slug']);
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('sku', 60)->nullable();
            $table->unsignedInteger('price')->nullable();
            $table->unsignedInteger('compare_price')->nullable();
            $table->integer('stock')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['property_id', 'position']);
        });

        Schema::create('product_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->string('thumb_path')->nullable();
            $table->string('alt', 160)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->index(['property_id', 'position']);
        });

        Schema::create('store_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number', 20);
            $table->string('token', 40)->unique();
            $table->string('idempotency_key', 64)->nullable();
            $table->string('status', 20)->default('recorded');
            $table->json('items');
            $table->unsignedInteger('subtotal');
            $table->unsignedInteger('shipping_cost');
            $table->unsignedInteger('shipping_discount')->default(0);
            $table->unsignedInteger('total');
            $table->string('payment_type', 20);
            $table->string('courier', 80)->nullable();
            $table->unsignedSmallInteger('unique_code')->nullable();
            $table->unsignedInteger('payment_amount')->nullable();
            $table->json('campaign')->nullable();
            $table->string('ref', 40)->nullable();
            $table->string('phone_hash', 64)->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->string('note', 500)->nullable();
            $table->json('crm_order')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'phone_hash', 'created_at']);
            $table->index(['tenant_id', 'ip_hash', 'created_at']);
        });

        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('store_order_id')->nullable()->constrained()->nullOnDelete();
            $table->json('lines');
            $table->string('status', 20)->default('held');
            $table->string('source', 20);
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
            $table->index(['lead_id', 'status']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('property_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('stock_reservation_id')->nullable()->constrained()->nullOnDelete();
            $table->integer('change');
            $table->integer('stock_after')->nullable();
            $table->string('reason', 20);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamps();
            $table->index(['property_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_reservations');
        Schema::dropIfExists('store_orders');
        Schema::dropIfExists('product_images');
        Schema::dropIfExists('product_variants');

        Schema::table('properties', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'slug']);
            $table->dropColumn(['store_visible', 'slug', 'store_description', 'stock', 'store_featured']);
        });

        Schema::dropIfExists('stores');
    }
};
