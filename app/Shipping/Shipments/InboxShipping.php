<?php

namespace App\Shipping\Shipments;

use App\Automation\RetailStages;
use App\Models\LeadActivity;
use App\Shipping\Carriers\ShipmentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The Inbox's one shipping mark per chat card, so an order that still needs someone is not lost among the chats, and
 * the filter "Closing (N)" that holds them all. A lead counts while
 *
 * (a) it sits in "Dikemas & dikirim" without an active resi, or with a resi issued but not printed yet
 *     (App\Shipping\Shipments\PackingState needs_resi / ready_print): green "OK";
 * (b) the buyer confirmed the order (activity order_recorded) but the lead is still in an earlier stage: green "OK";
 * (c) it sits in "Dikemas & dikirim" and the courier says its newest active parcel was not collected
 *     (PackingState pickup_failed, printed or not): red "Gagal jemput", until the courier's status moves on
 *     (picked up, on its way, cancelled) or the lead leaves that stage;
 * (d) it sits in "Dikemas & dikirim" and its newest active parcel could not be delivered or is coming back
 *     (delivery_failed / returning, not final): red "Gagal kirim", until the parcel is delivered, back at the shop,
 *     cancelled, or the lead leaves that stage (Prompt V).
 *
 * Only the newest parcel that is not cancelled counts (PackingState::forLeads), so an old failed pickup replaced by a
 * new parcel shows nothing. Everything else (waiting for pickup, on its way, failed delivery, the Everpro location)
 * lives in the Pengiriman menu and the Pipeline, not in the Inbox. Nothing here messages the buyer or moves the lead.
 */
final class InboxShipping
{
    public const OK = 'ok';

    public const PICKUP_FAILED = 'pickup_failed';

    public const DELIVERY_FAILED = 'delivery_failed';

    public const DELIVERY_FAILED_TOOLTIP = 'Kurir gagal mengantar paket, hubungi pembeli. Lihat tab Gagal dikirim di menu Pengiriman';

    public const TOOLTIP = 'Order OK, perlu ditangani di menu Pengiriman';

    public const PICKUP_FAILED_TOOLTIP = 'Kurir gagal menjemput paket, minta jemput ulang. Lihat tab Gagal dijemput di menu Pengiriman';

    public const FILTER_TOOLTIP = 'Order OK yang belum ditangani, paket yang gagal dijemput, dan paket yang gagal dikirim';

    /**
     * The marks of $leads, only for leads that need someone: the kind (ok / pickup_failed), the line shown in the
     * lead's details ("OK · belum ada resi", "OK · resi belum dicetak", "Gagal dijemput · minta jemput ulang"), why
     * (what stopped resi otomatis, or the courier's reason) and the parcel's resi.
     *
     * @return array<int, array{kind: string, label: string, reason: ?string, awb: ?string}> by lead id
     */
    public static function closings(Collection $leads): array
    {
        $stageId = PackingState::stageId();
        $leads = $leads->filter()->unique('id')->values();

        if ($leads->isEmpty()) {
            return [];
        }

        $states = PackingState::forLeads($leads);
        $recorded = self::recorded($leads->map(fn ($l) => $l->getKey())->all());
        $early = self::earlyStageIds();
        $out = [];

        foreach ($leads as $lead) {
            $state = $states[$lead->getKey()];

            if ($stageId !== null && (int) $lead->stage_id === $stageId) {
                if ($state->phase === PackingState::NEEDS_RESI) {
                    $out[$lead->getKey()] = self::mark(self::OK, 'OK · belum ada resi', $state->reason);
                } elseif ($state->phase === PackingState::READY) {
                    $out[$lead->getKey()] = self::mark(self::OK, 'OK · resi belum dicetak');
                } elseif ($state->phase === PackingState::PICKUP_FAILED) {
                    $out[$lead->getKey()] = self::mark(self::PICKUP_FAILED, 'Gagal dijemput · minta jemput ulang', filled($state->reason) ? (string) $state->reason : null, $state->shipment?->awb);
                } elseif ($state->shipment !== null && DeliveryFailures::inTab($state->shipment)) {
                    $parcel = $state->shipment;
                    $out[$lead->getKey()] = self::mark(self::DELIVERY_FAILED,
                        $parcel->status === ShipmentStatus::RETURNING ? 'Gagal dikirim · paket sedang dikembalikan' : 'Gagal dikirim · hubungi pembeli',
                        $parcel->deliveryFailedReason(), $parcel->awb);
                }

                continue;
            }

            if ($state->shipment === null && blank($lead->tracking_number) && isset($recorded[$lead->getKey()]) && in_array((int) $lead->stage_id, $early, true)) {
                $out[$lead->getKey()] = self::mark(self::OK, 'OK · belum ada resi', 'pembeli sudah konfirmasi pesanan; pindahkan ke Dikemas & dikirim');
            }
        }

        return $out;
    }

    /**
     * The leads that need someone among the chats $visible may see (also beyond the newest 100): the filter "Closing".
     *
     * @return array<int, array{kind: string, label: string, reason: ?string, awb: ?string}> by lead id, as closings()
     */
    public static function waiting(Builder $visible): array
    {
        $stageId = PackingState::stageId();
        $early = self::earlyStageIds();

        $leads = (clone $visible)->whereHas('conversation')->where(fn (Builder $q) => $q
            ->when($stageId, fn ($q) => $q->orWhere('leads.stage_id', $stageId))
            ->orWhere(fn ($q) => $q->whereIn('leads.stage_id', $early ?: [0])->whereIn('leads.id', LeadActivity::query()->where('type', 'order_recorded')->select('lead_id'))))
            ->limit(500)->get();

        return self::closings($leads);
    }

    /** How many of closings() / waiting() are failed pickups: the "· N gagal jemput" on the filter chip. */
    public static function pickupFailedCount(array $marks): int
    {
        return count(array_filter($marks, fn (array $mark) => $mark['kind'] === self::PICKUP_FAILED));
    }

    /** How many of closings() / waiting() are failed deliveries: the "· N gagal kirim" on the filter chip. */
    public static function deliveryFailedCount(array $marks): int
    {
        return count(array_filter($marks, fn (array $mark) => $mark['kind'] === self::DELIVERY_FAILED));
    }

    /** @return array{kind: string, label: string, reason: ?string, awb: ?string} */
    private static function mark(string $kind, string $label, ?string $reason = null, ?string $awb = null): array
    {
        return ['kind' => $kind, 'label' => $label, 'reason' => $reason, 'awb' => $awb];
    }

    /** @return array<int, true> leads with a recorded order */
    private static function recorded(array $ids): array
    {
        return LeadActivity::query()->whereIn('lead_id', $ids)->where('type', 'order_recorded')->distinct()->pluck('lead_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    /** Stages before "Dikemas & dikirim" (inquiry, order, payment) where a confirmed order may still sit. */
    private static function earlyStageIds(): array
    {
        $stages = new RetailStages;

        return array_values(array_filter(array_map(fn (string $key) => $stages->stage($key)?->getKey(), [RetailStages::INQUIRY, RetailStages::ORDER, RetailStages::PAYMENT])));
    }
}
