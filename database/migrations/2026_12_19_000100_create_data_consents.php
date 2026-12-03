<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt Z: an agency's consent to let the platform's operators download its lead data (data_consents, one row per
 * change: granted or revoked, by whom, which version of the text; the newest row counts, none = not granted), and
 * the two-step verification (authenticator app) of the platform admins (users.app_authentication_*), required
 * before that download.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 40);
            $table->boolean('granted');
            $table->string('text_version', 20);
            $table->text('text');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'kind', 'id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->text('app_authentication_secret')->nullable();
            $table->text('app_authentication_recovery_codes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['app_authentication_secret', 'app_authentication_recovery_codes']);
        });
        Schema::dropIfExists('data_consents');
    }
};
