<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt AY: "Quicker Partner", the affiliate programme of an agency's online store. Only adds tables and two
 * nullable columns on store_orders; nothing existing changes.
 *
 * - affiliate_programs: one per agency; the switch (off) and every amount the owner saves (none until saved).
 * - affiliates: a store customer (Prompt AX account) who joined; payout account encrypted, one per number.
 * - affiliate_clicks: one opened affiliate link (the attribution cookie holds a random token, kept here as a hash).
 * - affiliate_commissions: one line per order, tier top-up or bonus: pending -> approved -> paid, or void.
 * - affiliate_payouts: a payout the owner made by hand and marked paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_programs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->boolean('manual_approval')->default(false);
            $table->json('settings')->nullable();
            $table->timestamp('configured_at')->nullable();
            $table->foreignId('configured_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('affiliates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('phone_hash', 64);
            $table->string('code', 16);
            $table->string('nickname', 40);
            $table->string('channel', 20)->nullable();
            $table->text('payout_provider');
            $table->text('payout_number');
            $table->text('payout_holder');
            $table->string('status', 12)->default('pending');
            $table->string('status_note', 300)->nullable();
            $table->timestamp('terms_accepted_at');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamp('stopped_at')->nullable();
            $table->json('device_hashes')->nullable();
            $table->timestamp('sample_sent_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'phone_hash']);
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('affiliate_clicks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('affiliate_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->foreignId('property_id')->nullable()->constrained()->nullOnDelete();
            $table->string('device_hash', 64)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['tenant_id', 'affiliate_id', 'created_at']);
        });

        Schema::create('affiliate_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('affiliate_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('amount');
            $table->date('paid_on');
            $table->string('note', 300)->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'affiliate_id']);
        });

        Schema::create('affiliate_commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('affiliate_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_order_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('type', 12)->default('order');
            $table->string('status', 10)->default('pending');
            $table->unsignedInteger('amount')->default(0);
            $table->unsignedSmallInteger('packages')->default(0);
            $table->json('rules')->nullable();
            $table->char('month', 7)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->string('void_reason', 200)->nullable();
            $table->foreignId('affiliate_payout_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'affiliate_id', 'status']);
            $table->index(['tenant_id', 'status', 'type']);
        });

        Schema::table('store_orders', function (Blueprint $table) {
            $table->foreignId('affiliate_id')->nullable()->after('ref')->constrained()->nullOnDelete();
            $table->unsignedInteger('affiliate_discount')->default(0)->after('affiliate_id');
        });
    }

    public function down(): void
    {
        Schema::table('store_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('affiliate_id');
            $table->dropColumn('affiliate_discount');
        });
        Schema::dropIfExists('affiliate_commissions');
        Schema::dropIfExists('affiliate_payouts');
        Schema::dropIfExists('affiliate_clicks');
        Schema::dropIfExists('affiliates');
        Schema::dropIfExists('affiliate_programs');
    }
};
