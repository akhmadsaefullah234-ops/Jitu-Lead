<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt AX: optional customer accounts of the online store, signed in with a WhatsApp number and a one-time code.
 * Only adds tables; nothing existing changes.
 *
 * - store_customers: one per (agency, WhatsApp number), linked to the buyer's lead when there is one.
 * - store_customer_addresses: saved addresses, the raw parts as the checkout sends them, one primary.
 * - store_login_codes: one-time codes, kept only as a hash, 5 minutes, 5 tries.
 * - store_customer_sessions: a signed-in browser, kept only as a hash of its cookie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->string('phone', 20);
            $table->string('phone_hash', 64);
            $table->string('name', 120)->nullable();
            $table->string('email', 190)->nullable();
            $table->boolean('promo_opt_in')->default(false);
            $table->timestamp('promo_opt_in_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'phone']);
            $table->index(['tenant_id', 'phone_hash']);
        });

        Schema::create('store_customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_customer_id')->constrained()->cascadeOnDelete();
            $table->string('label', 40)->nullable();
            $table->string('recipient', 120);
            $table->json('parts');
            $table->text('summary')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
            $table->index(['tenant_id', 'store_customer_id']);
        });

        Schema::create('store_login_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('token', 40)->unique();
            $table->text('phone');
            $table->string('phone_hash', 64);
            $table->string('ip_hash', 64);
            $table->string('code_hash', 64)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->boolean('sent')->default(false);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'phone_hash', 'created_at']);
            $table->index(['tenant_id', 'ip_hash', 'created_at']);
            $table->index(['tenant_id', 'created_at']);
        });

        Schema::create('store_customer_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_customer_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('host', 253);
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_customer_sessions');
        Schema::dropIfExists('store_login_codes');
        Schema::dropIfExists('store_customer_addresses');
        Schema::dropIfExists('store_customers');
    }
};
