<?php

namespace App\Shipping\Buyers;

use App\Models\Lead;
use App\Models\Shipment;
use App\Shipping\Carriers\ShipmentStatus;
use App\Shipping\Shipments\LinkPayment;
use App\Support\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * "Riwayat Pembeli" (Prompt W): every buyer of the current agency with what happened to their parcels, read live from
 * leads and shipments (no second copy of the data). A buyer is one normalized phone number (leads.phone is stored as
 * +62...), so repeat orders on other leads and on the same lead count together; a lead without a phone is its own
 * buyer. The group follows the newest parcel's courier status, never the lead's stage ("Selesai" can hold a return):
 *
 * - success: the newest parcel was delivered;
 * - returned: it is coming back or came back;
 * - process: it failed to deliver or is still on its way / waiting (also a resi linked without tracking);
 * - not_sent: no parcel and no resi yet.
 *
 * Cancelled parcels and resi that were never made do not count. Only the current agency's rows are read (tenant scope).
 */
final class BuyerHistory
{
    public const SUCCESS = 'success';

    public const RETURNED = 'returned';

    public const PROCESS = 'process';

    public const NOT_SENT = 'not_sent';

    public const GROUPS = [
        self::SUCCESS => 'Sukses diterima',
        self::RETURNED => 'Retur',
        self::PROCESS => 'Gagal/dalam proses',
        self::NOT_SENT => 'Belum dikirim',
    ];

    public const RETURN_STATUSES = [ShipmentStatus::RETURNING, ShipmentStatus::RETURNED];

    private const LEAD_COLUMNS = ['id', 'name', 'phone', 'shipping_address', 'shipping_address_parts', 'property_id', 'payment_type', 'courier', 'deal_value',
        'order_items', 'shipping_cost', 'tracking_number', 'created_at', 'ad_title', 'ad_id', 'lead_source_id', 'stage_id', 'variant'];

    /**
     * One row per buyer: buyers with parcels first, newest activity first.
     *
     * @param  Builder<Lead>|null  $leads  the leads to read (default: every lead of the agency)
     * @return Collection<int, BuyerRow>
     */
    public static function rows(?Builder $leads = null): Collection
    {
        $leads = ($leads ?? Lead::query())->with(['property:id,name', 'source:id,name'])->get(self::LEAD_COLUMNS);

        return self::fromLeads($leads, self::parcelsOf($leads->pluck('id')->all()));
    }

    /**
     * Every parcel that counts (not cancelled, not refused before booking), by lead id.
     *
     * @return Collection<int, Collection<int, Shipment>>
     */
    public static function parcelsOf(array $leadIds): Collection
    {
        if ($leadIds === []) {
            return collect();
        }

        return collect($leadIds)->chunk(1000)->flatMap(fn (Collection $ids) => Shipment::query()->whereIn('lead_id', $ids->all())
            ->whereNotIn('state', [Shipment::CANCELLED, Shipment::FAILED])->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', ShipmentStatus::CANCELLED))
            ->orderBy('id')->get(['id', 'lead_id', 'awb', 'courier', 'state', 'status', 'status_reason', 'events', 'is_cod', 'cod_amount', 'created_at', 'final_at',
                'delivery_failed_at', 'return_cause', 'tracked_at', 'updated_at']))
            ->groupBy('lead_id');
    }

    /**
     * @param  Collection<int, Lead>  $leads
     * @param  Collection<int, Collection<int, Shipment>>  $parcels  by lead id
     * @return Collection<int, BuyerRow>
     */
    public static function fromLeads(Collection $leads, Collection $parcels): Collection
    {
        return $leads->groupBy(fn (Lead $l) => filled($l->phone) ? $l->phone : 'lead-'.$l->getKey())
            ->map(function (Collection $own, string $key) use ($parcels) {
                $own = $own->sortBy('id')->values();
                $mine = $own->flatMap(fn (Lead $l) => ($parcels->get($l->getKey()) ?? collect())->each(fn (Shipment $s) => $s->setRelation('lead', $l)))
                    ->sortBy('id')->values();

                return self::row($own, $mine);
            })
            ->sortBy([fn (BuyerRow $a, BuyerRow $b) => ($b->parcels > 0) <=> ($a->parcels > 0), fn (BuyerRow $a, BuyerRow $b) => ($b->lastAt?->getTimestamp() ?? 0) <=> ($a->lastAt?->getTimestamp() ?? 0)])->values();
    }

    /** @param  Collection<int, Lead>  $leads  @param  Collection<int, Shipment>  $parcels */
    private static function row(Collection $leads, Collection $parcels): BuyerRow
    {
        $latestLead = $leads->last();
        $newest = $parcels->last();
        $delivered = $parcels->filter(fn (Shipment $s) => $s->status === ShipmentStatus::DELIVERED);
        $returned = $parcels->filter(fn (Shipment $s) => in_array($s->status, self::RETURN_STATUSES, true));
        $failed = $parcels->filter(fn (Shipment $s) => self::everFailed($s));

        $group = match (true) {
            $newest === null => $leads->contains(fn (Lead $l) => filled($l->tracking_number)) ? self::PROCESS : self::NOT_SENT,
            $newest->status === ShipmentStatus::DELIVERED => self::SUCCESS,
            in_array($newest->status, self::RETURN_STATUSES, true) => self::RETURNED,
            default => self::PROCESS,
        };

        $parts = (array) $latestLead->shipping_address_parts;

        return new BuyerRow(
            key: filled($latestLead->phone) ? (string) $latestLead->phone : 'lead-'.$latestLead->getKey(),
            name: (string) $latestLead->name,
            phone: $latestLead->phone,
            leadIds: $leads->pluck('id')->map(fn ($id) => (int) $id)->all(),
            latestLead: $latestLead,
            group: $group,
            parcels: $parcels->count(),
            delivered: $delivered->count(),
            returned: $returned->count(),
            failedAttempts: $failed->sum(fn (Shipment $s) => max(1, $s->deliveryAttempts())),
            deliveredValue: (int) $delivered->sum(fn (Shipment $s) => self::value($s)),
            address: (string) ($latestLead->shipping_address ?? ''),
            kecamatan: (string) ($parts['kecamatan'] ?? ''),
            kota: (string) ($parts['kota'] ?? ''),
            courier: $newest?->courier ?: ($latestLead->courier ?: null),
            returnReasons: $returned->map(fn (Shipment $s) => self::returnReason($s))->values()->all(),
            lastAt: $newest?->created_at ?? $latestLead->created_at,
            shipments: $parcels,
        );
    }

    /** The courier ever failed to deliver this parcel (its status or an event). */
    public static function everFailed(Shipment $shipment): bool
    {
        return $shipment->status === ShipmentStatus::DELIVERY_FAILED || $shipment->delivery_failed_at !== null
            || collect((array) $shipment->events)->contains(fn ($e) => is_array($e) && ($e['status'] ?? null) === ShipmentStatus::DELIVERY_FAILED);
    }

    /** What a delivered parcel was worth: its COD amount, else the order's total. */
    public static function value(Shipment $shipment): int
    {
        if ($shipment->is_cod && (int) $shipment->cod_amount > 0) {
            return (int) $shipment->cod_amount;
        }

        return $shipment->lead ? (int) (LinkPayment::leadTotal($shipment->lead) ?? 0) : 0;
    }

    /** "Kesalahan pembeli (resi JNE001, 12 Nov 2026)", or "alasan belum dicatat (...)". */
    public static function returnReason(Shipment $shipment): string
    {
        $cause = Shipment::RETURN_CAUSES[$shipment->return_cause] ?? 'alasan belum dicatat';

        return $cause.' ('.self::evidence($shipment).')';
    }

    /** "resi JNE001, 12 Nov 2026": which parcel and when it failed (else when it was made). */
    public static function evidence(Shipment $shipment): string
    {
        $tz = config('app.timezone');
        $at = $shipment->delivery_failed_at ?? $shipment->final_at ?? $shipment->created_at;

        return implode(', ', array_filter(['resi '.($shipment->awb ?: '#'.$shipment->getKey()), $at instanceof Carbon ? $at->copy()->timezone(self::tz())->translatedFormat('d M Y') : null]));
    }

    public static function tz(): string
    {
        return app(CurrentTenant::class)->get()?->timezone ?: 'Asia/Jakarta';
    }
}
