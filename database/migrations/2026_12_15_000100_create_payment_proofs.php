<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bukti transfer lewat halaman unggah (Prompt AK, 2-12-2026). New tables only.
 * - payment_proof_links: the buyer's signed upload page /bukti/{token}, one per purchase (lead), valid until the
 *   payment deadline plus 3 days.
 * - payment_proofs: each uploaded file (at most 3 waiting per purchase), kept on the private "proofs" disk under
 *   {tenant}/{lead}/ with a random name; rejected_at is set by "Bukti belum sesuai".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_proof_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->string('token', 40)->unique();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['tenant_id', 'lead_id']);
        });

        Schema::create('payment_proofs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_proof_link_id')->constrained()->cascadeOnDelete();
            $table->string('path', 255);
            $table->string('mime', 50);
            $table->unsignedInteger('size');
            $table->string('note', 500)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'lead_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_proofs');
        Schema::dropIfExists('payment_proof_links');
    }
};
