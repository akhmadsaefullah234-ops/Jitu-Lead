<?php

use App\Models\Shipment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengiriman > "Gagal dikirim" (Prompt V): when the courier first failed to deliver the parcel (kept by Shipment's
 * saving hook from shipments.events, filled here for the parcels already failed), what CS last noted about it, and
 * the structured cause of a failed or returned delivery (buyer, courier, address, other) used by the buyer history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->timestamp('delivery_failed_at')->nullable()->after('pickup_failed_at');
            $table->string('return_cause', 20)->nullable()->after('delivery_failed_at');
            $table->timestamp('return_cause_at')->nullable()->after('return_cause');
            $table->foreignId('return_cause_by')->nullable()->after('return_cause_at')->constrained('users')->nullOnDelete();
            $table->string('cs_outcome', 30)->nullable()->after('return_cause_by');
            $table->text('cs_note')->nullable()->after('cs_outcome');
            $table->timestamp('cs_noted_at')->nullable()->after('cs_note');
            $table->foreignId('cs_noted_by')->nullable()->after('cs_noted_at')->constrained('users')->nullOnDelete();
            $table->index(['tenant_id', 'status', 'delivery_failed_at']);
        });

        Shipment::backfillDeliveryFailedAt();
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'status', 'delivery_failed_at']);
            $table->dropConstrainedForeignId('return_cause_by');
            $table->dropConstrainedForeignId('cs_noted_by');
            $table->dropColumn(['delivery_failed_at', 'return_cause', 'return_cause_at', 'cs_outcome', 'cs_note', 'cs_noted_at']);
        });
    }
};
