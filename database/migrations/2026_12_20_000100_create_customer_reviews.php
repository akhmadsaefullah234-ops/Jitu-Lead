<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt AG: Review Pelanggan. A review of a product (and variant) from a buyer: a photo, a video, a quote, or a
 * chat picture made from chosen messages (names, numbers, addresses and resi hidden). Candidate until an admin
 * approves it; sent only with the buyer's permission. wa_conversations.reviews_sent_at keeps the AI at one send of
 * reviews per conversation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('property_id')->nullable()->constrained('properties')->nullOnDelete();
            $table->string('variant', 120)->nullable();
            $table->string('kind', 10); // photo | video | quote | chat
            $table->string('path')->nullable();
            $table->string('original_name')->nullable();
            $table->text('quote')->nullable();
            $table->json('message_ids')->nullable();
            $table->string('source', 10); // auto | inbox | upload
            $table->string('status', 12)->default('candidate'); // candidate | approved | rejected
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('permission', 10)->default('none'); // none | requested | granted | declined | revoked
            $table->timestamp('permission_at')->nullable();
            $table->foreignId('permission_message_id')->nullable()->constrained('wa_messages')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'status', 'permission']);
            $table->index(['tenant_id', 'lead_id']);
        });

        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->timestamp('reviews_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('wa_conversations', fn (Blueprint $table) => $table->dropColumn('reviews_sent_at'));
        Schema::dropIfExists('customer_reviews');
    }
};
