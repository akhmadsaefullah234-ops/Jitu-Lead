<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt W: riwayat pembeli and peringatan risiko retur.
 *
 * - audit_logs: who did what with personal data (an export of buyers, a correction of a buyer's level, later the
 *   platform's lead download). tenant_id is the agency the data belongs to (null: platform-wide).
 * - buyer_risk_overrides: an admin's correction of one buyer's level (by normalized phone, per agency). level null =
 *   the assessment was removed. Deleted with the buyer's last lead.
 * - leads.risk_approved_at/by: CS approved resi otomatis of a COD order whose buyer is "Tinggi" (hold switch on).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 60);
            $table->string('description', 500)->nullable();
            $table->json('meta')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'created_at']);
            $table->index(['action', 'created_at']);
        });

        Schema::create('buyer_risk_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('phone', 32);
            $table->string('level', 20)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'phone']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('risk_approved_at')->nullable();
            $table->foreignId('risk_approved_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('risk_approved_by');
            $table->dropColumn('risk_approved_at');
        });
        Schema::dropIfExists('buyer_risk_overrides');
        Schema::dropIfExists('audit_logs');
    }
};
