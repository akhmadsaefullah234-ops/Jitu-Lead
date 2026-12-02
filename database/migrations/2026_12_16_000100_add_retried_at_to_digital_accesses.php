<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Akses digital satu kali unduh (Prompt AN, 2-12-2026). Additive only: digital_accesses.retried_at marks the one
 * automatic retry a link allows (same IP and browser, within 10 minutes of the counted download), so a download that
 * failed half way does not use up the buyer's limit (App\Digital\DigitalAccesses::useRetry).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('digital_accesses', function (Blueprint $table) {
            $table->timestamp('retried_at')->nullable()->after('last_user_agent');
        });
    }

    public function down(): void
    {
        Schema::table('digital_accesses', function (Blueprint $table) {
            $table->dropColumn('retried_at');
        });
    }
};
