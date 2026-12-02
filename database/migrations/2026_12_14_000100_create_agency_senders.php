<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Email pengirim per agensi (Prompt AJ, 2-12-2026). A new table only, so every agency keeps the platform sender until
 * the platform owner fills /admin > Agensi > Email pengirim and ticks "Domain sudah diverifikasi di Resend".
 * One sender per agency; `domain` (the part after @ of `address`) is unique so two agencies never share one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_senders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('address', 254);
            $table->string('domain', 253)->unique();
            $table->string('reply_to', 254)->nullable();
            $table->boolean('verified')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_senders');
    }
};
