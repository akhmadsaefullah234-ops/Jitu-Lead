<?php

use App\Models\Shipment;
use App\Shipping\Carriers\ShipmentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When the courier's current run of "pickup_failed" began (Pengiriman > Gagal dijemput, oldest first). Kept by
 * Shipment's saving hook from shipments.events; filled here for the parcels already failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->timestamp('pickup_failed_at')->nullable()->after('status_reason');
            $table->index(['tenant_id', 'status', 'pickup_failed_at']);
        });

        DB::table('shipments')->where('status', ShipmentStatus::PICKUP_FAILED)->orderBy('id')
            ->each(function (object $row) {
                $at = Shipment::pickupFailedSince(json_decode((string) $row->events, true) ?: [])
                    ?? $row->tracked_at ?? $row->updated_at;
                DB::table('shipments')->where('id', $row->id)->update(['pickup_failed_at' => $at]);
            });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'status', 'pickup_failed_at']);
            $table->dropColumn('pickup_failed_at');
        });
    }
};
