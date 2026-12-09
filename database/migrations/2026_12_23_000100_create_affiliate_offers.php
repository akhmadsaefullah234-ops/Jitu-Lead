<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt BA: the affiliate programme offered once to buyers whose parcel arrived. Adds affiliate_programs.offer (the
 * agency's switch, days after delivery, daily limit and text; off by default) and affiliate_offers: one row per
 * WhatsApp number (hashed), never the message text. Nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_programs', function (Blueprint $table) {
            $table->json('offer')->nullable()->after('settings');
        });

        Schema::create('affiliate_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('phone_hash', 64);
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('shipment_id')->nullable()->constrained()->nullOnDelete();
            // sent, failed (WhatsApp refused it; never tried again) or opted_out (the buyer wrote STOP, before or after).
            $table->string('status', 12);
            $table->string('result', 200)->nullable();
            $table->timestamp('offered_at')->nullable();
            $table->timestamp('opted_out_at')->nullable();
            $table->unsignedBigInteger('opt_out_message_id')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'phone_hash']);
            $table->index(['tenant_id', 'offered_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affiliate_offers');
        Schema::table('affiliate_programs', fn (Blueprint $table) => $table->dropColumn('offer'));
    }
};
