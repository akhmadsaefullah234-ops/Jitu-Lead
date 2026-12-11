<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Shipping\Carriers\ShipmentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One parcel booked with a courier aggregator for a lead (App\Shipping\Shipments\Shipments). client_order_no is
 * stable per order ("JL-{tenant}-{lead}-{n}"), so a double click or a retry never books twice. events holds the
 * parcel's journey, newest last. "Hapus" (Shipments::delete) soft deletes a parcel that is no longer live at the
 * provider: it leaves every list, tab, count and check, and its order number is never reused.
 */
#[Fillable(['lead_id', 'provider', 'client_order_no', 'sequence', 'order_id', 'awb', 'courier', 'rate_code', 'state', 'status', 'raw_status', 'status_reason',
    'is_cod', 'cod_amount', 'price', 'charged', 'weight_grams', 'label_url', 'request', 'events', 'error', 'attempts', 'awb_notified_at', 'tracked_at', 'final_at', 'cancelled_at',
    'provider_order_no', 'cod_fee', 'cod_disbursement', 'cashback', 'source', 'track_failures', 'untrackable_at', 'linked_at', 'label_path', 'label_saved_at', 'label_attempts', 'label_failed_at', 'printed_at', 'printed_by',
    'print_count', 'automatic', 'balance_wait_at', 'balance_needed', 'return_cause', 'return_cause_at', 'return_cause_by', 'cs_outcome', 'cs_note', 'cs_noted_at', 'cs_noted_by'])]
class Shipment extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    /** Being booked (the order call is queued or running). */
    public const PENDING = 'pending';

    /** Booked, waiting for the tracking number. */
    public const ORDERED = 'ordered';

    /** Has a tracking number. */
    public const SHIPPED = 'shipped';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    /** Booked through JITU LEAD. */
    public const AUTO = 'auto';

    /** A tracking number made elsewhere (the provider's own app) and linked to the lead: no order to cancel or label. */
    public const MANUAL = 'manual';

    /** Tracking that does not know a linked number stops after this many tries. */
    public const MAX_TRACK_FAILURES = 3;

    protected function casts(): array
    {
        return [
            'is_cod' => 'boolean', 'request' => 'array', 'events' => 'array',
            'awb_notified_at' => 'datetime', 'tracked_at' => 'datetime', 'final_at' => 'datetime', 'cancelled_at' => 'datetime',
            'untrackable_at' => 'datetime', 'linked_at' => 'datetime', 'label_saved_at' => 'datetime', 'label_failed_at' => 'datetime',
            'printed_at' => 'datetime', 'automatic' => 'boolean', 'balance_wait_at' => 'datetime', 'balance_needed' => 'integer',
            'cod_fee' => 'integer', 'cod_disbursement' => 'integer', 'cashback' => 'integer', 'pickup_failed_at' => 'datetime',
            'delivery_failed_at' => 'datetime', 'return_cause_at' => 'datetime', 'cs_noted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // pickup_failed_at follows the status and events, whatever wrote them (tracking, callback, a person).
        static::saving(function (Shipment $shipment) {
            if ($shipment->status !== ShipmentStatus::PICKUP_FAILED) {
                $shipment->pickup_failed_at = null;
            } elseif ($shipment->isDirty(['status', 'events']) || $shipment->pickup_failed_at === null) {
                $shipment->pickup_failed_at = self::pickupFailedSince((array) $shipment->events)
                    ?? ($shipment->getOriginal('status') === ShipmentStatus::PICKUP_FAILED ? $shipment->getOriginal('pickup_failed_at') : null)
                    ?? now();
            }

            // delivery_failed_at: the first failed delivery of the parcel, while it is failed, coming back or back.
            if (! in_array($shipment->status, self::DELIVERY_PROBLEM, true)) {
                $shipment->delivery_failed_at = null;
            } elseif ($shipment->isDirty(['status', 'events']) || $shipment->delivery_failed_at === null) {
                $shipment->delivery_failed_at = self::deliveryFailedSince((array) $shipment->events)
                    ?? (in_array($shipment->getOriginal('status'), self::DELIVERY_PROBLEM, true) ? $shipment->getOriginal('delivery_failed_at') : null)
                    ?? now();
            }
        });
    }

    /** Courier statuses of a parcel that did not reach the buyer: failed, coming back, back at the shop. */
    public const DELIVERY_PROBLEM = [ShipmentStatus::DELIVERY_FAILED, ShipmentStatus::RETURNING, ShipmentStatus::RETURNED];

    /** Why a delivery failed or came back (Catat tindak lanjut). A courier's fault never counts against the buyer. */
    public const CAUSE_BUYER = 'buyer';

    public const CAUSE_COURIER = 'courier';

    public const CAUSE_ADDRESS = 'address';

    public const CAUSE_OTHER = 'other';

    public const RETURN_CAUSES = [
        self::CAUSE_BUYER => 'Kesalahan pembeli',
        self::CAUSE_COURIER => 'Kesalahan kurir',
        self::CAUSE_ADDRESS => 'Alamat',
        self::CAUSE_OTHER => 'Lainnya',
    ];

    /** What CS did about a failed delivery (Catat tindak lanjut), and the cause it suggests. */
    public const CS_OUTCOMES = [
        'redeliver' => 'Antar ulang diminta',
        'address_updated' => 'Alamat diperbarui',
        'refused' => 'Pembeli menolak',
        'unreachable' => 'Tidak bisa dihubungi',
    ];

    public const OUTCOME_CAUSE = [
        'address_updated' => self::CAUSE_ADDRESS,
        'refused' => self::CAUSE_BUYER,
        'unreachable' => self::CAUSE_BUYER,
    ];

    /**
     * When the courier first failed to deliver this parcel: the first delivery_failed (or returning) event. A
     * new attempt that fails again keeps the first date, so "lama gagal" counts from the first failure.
     *
     * @param  list<array{at?: string, status?: ?string}>  $events
     */
    public static function deliveryFailedSince(array $events): ?Carbon
    {
        $first = collect($events)->filter(fn ($e) => is_array($e) && filled($e['at'] ?? null)
            && in_array($e['status'] ?? null, [ShipmentStatus::DELIVERY_FAILED, ShipmentStatus::RETURNING], true))
            ->sortBy('at')->first();

        return $first === null ? null : Carbon::parse($first['at'])->setTimezone(config('app.timezone'));
    }

    /**
     * Fills delivery_failed_at of failed, returning and returned parcels that have none (the migration of Prompt V),
     * from their events, else when they were last tracked or updated. Raw queries: no hook, no timestamps touched.
     */
    public static function backfillDeliveryFailedAt(): int
    {
        $count = 0;

        DB::table('shipments')->whereIn('status', self::DELIVERY_PROBLEM)->whereNull('delivery_failed_at')->orderBy('id')
            ->each(function (object $row) use (&$count) {
                $at = self::deliveryFailedSince(json_decode((string) $row->events, true) ?: []) ?? $row->tracked_at ?? $row->updated_at;
                $count += DB::table('shipments')->where('id', $row->id)->update(['delivery_failed_at' => $at]);
            });

        return $count;
    }

    /** Failed delivery attempts: each move into delivery_failed in the events (at least 1 while failed). */
    public function deliveryAttempts(): int
    {
        $count = 0;
        $previous = null;

        foreach (collect((array) $this->events)->filter(fn ($e) => is_array($e) && ($e['status'] ?? null) !== null)->sortBy(fn ($e) => $e['at'] ?? '') as $event) {
            if ($event['status'] === ShipmentStatus::DELIVERY_FAILED && $previous !== ShipmentStatus::DELIVERY_FAILED) {
                $count++;
            }
            $previous = $event['status'];
        }

        return max($count, in_array($this->status, self::DELIVERY_PROBLEM, true) ? 1 : 0);
    }

    /** The courier's last word on the failed delivery: the status reason, else the newest failed/returning event's text. */
    public function deliveryFailedReason(): ?string
    {
        if (filled($this->status_reason)) {
            return (string) $this->status_reason;
        }

        $event = collect((array) $this->events)->filter(fn ($e) => is_array($e) && in_array($e['status'] ?? null, self::DELIVERY_PROBLEM, true) && filled($e['description'] ?? null))
            ->sortBy(fn ($e) => $e['at'] ?? '')->last();

        return $event['description'] ?? null;
    }

    public function parcelFollowUp(): HasOne
    {
        return $this->hasOne(ParcelFollowUp::class);
    }

    public function csNoter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cs_noted_by');
    }

    /**
     * When the courier's current run of failed pickups began: the first pickup_failed event after the last event
     * with another known status (an event without a status, e.g. a note, changes nothing). Null when the events
     * hold no pickup_failed after that, e.g. the status came before its event.
     *
     * @param  list<array{at?: string, status?: ?string}>  $events
     */
    public static function pickupFailedSince(array $events): ?Carbon
    {
        $since = null;

        foreach (collect($events)->filter(fn ($e) => is_array($e) && filled($e['at'] ?? null))->sortBy('at') as $event) {
            $status = $event['status'] ?? null;

            if ($status === ShipmentStatus::PICKUP_FAILED) {
                $since ??= $event['at'];
            } elseif ($status !== null) {
                $since = null;
            }
        }

        return $since === null ? null : Carbon::parse($since)->setTimezone(config('app.timezone'));
    }

    /** The courier's reason for the failed pickup: the status reason, else the newest pickup_failed event's text. */
    public function pickupFailedReason(): ?string
    {
        if (filled($this->status_reason)) {
            return (string) $this->status_reason;
        }

        $event = collect((array) $this->events)->filter(fn ($e) => is_array($e) && ($e['status'] ?? null) === ShipmentStatus::PICKUP_FAILED && filled($e['description'] ?? null))->last();

        return $event['description'] ?? null;
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function printer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'printed_by');
    }

    /** Has a label to print: booked here (not a linked number) with a tracking number, not cancelled. */
    public function printable(): bool
    {
        return ! $this->manual() && filled($this->awb) && $this->state === self::SHIPPED;
    }

    public function notices(): HasMany
    {
        return $this->hasMany(ShipmentNotice::class);
    }

    public function isFinal(): bool
    {
        return $this->final_at !== null || $this->state === self::CANCELLED;
    }

    /** Still open at the courier: not booked yet, or booked and not yet collected. */
    /**
     * "Coba lagi": refused by the provider before it took the order (sent again as it is), or booked without a
     * tracking number yet and stuck (only the number is asked for again: never a second order).
     */
    public function retryable(): bool
    {
        return ! $this->manual() && (($this->state === self::FAILED && $this->order_id === null)
            || ($this->state === self::ORDERED && blank($this->awb) && filled($this->error))
            || $this->waitingBalance());
    }

    /**
     * "Menunggu saldo": held because the provider's balance does not cover the shipping, either before the order
     * was made (no order at the provider) or when its tracking number was asked for. Tried again by itself once the
     * balance is enough (shipping:balance-wait), or with "Coba lagi"; never booked a second time.
     */
    public function waitingBalance(): bool
    {
        return $this->balance_wait_at !== null && in_array($this->state, [self::PENDING, self::ORDERED], true) && blank($this->awb);
    }

    public function cancellable(): bool
    {
        return $this->source !== self::MANUAL && ((in_array($this->state, [self::ORDERED, self::SHIPPED], true) && in_array($this->status, [null, ShipmentStatus::AWB_CREATED, ShipmentStatus::PICKUP_FAILED], true))
            || ($this->state === self::PENDING && $this->waitingBalance()));
    }

    /**
     * "Hapus" (off the lists only, nothing is sent to the provider): allowed only when no order of this parcel is
     * live at the provider. Cancelled; refused before the provider took it (no order, no tracking number); or a
     * number linked from the provider's own app, which has no order here. A live order is cancelled first.
     */
    public function deletable(): bool
    {
        return $this->state === self::CANCELLED
            || ($this->state === self::FAILED && blank($this->order_id) && blank($this->provider_order_no) && blank($this->awb))
            || $this->manual();
    }

    /** Collected by the courier and still on its way: only the provider can stop it now. */
    public function pickedUp(): bool
    {
        return ! $this->manual() && $this->state === self::SHIPPED && $this->final_at === null
            && in_array($this->status, [ShipmentStatus::PICKED_UP, ShipmentStatus::IN_TRANSIT, ShipmentStatus::OUT_FOR_DELIVERY], true);
    }

    public function manual(): bool
    {
        return $this->source === self::MANUAL;
    }

    /** The provider does not know this linked number; tracking stopped. */
    public function untrackable(): bool
    {
        return $this->untrackable_at !== null;
    }

    public function needsAction(): bool
    {
        return in_array($this->status, [ShipmentStatus::DELIVERY_FAILED, ShipmentStatus::PICKUP_FAILED], true) && $this->final_at === null;
    }

    /** A parcel on its way whose status has not been refreshed for this many hours is flagged red (tracking missed). */
    public const STALE_TRACKING_HOURS = 6;

    /** When the parcel's status was last read from the provider (tracking or callback), else when it got its number. */
    public function lastUpdatedAt(): ?Carbon
    {
        return $this->tracked_at ?? $this->awb_notified_at ?? ($this->awb ? $this->updated_at : null);
    }

    /** Still on its way, tracked by us, and not refreshed for STALE_TRACKING_HOURS. */
    public function trackingStale(): bool
    {
        $at = $this->lastUpdatedAt();

        return $this->state === self::SHIPPED && $this->final_at === null && filled($this->awb) && $this->untrackable_at === null
            && $at !== null && $at->lt(now()->subHours(self::STALE_TRACKING_HOURS));
    }

    /** Parcels on their way not refreshed for STALE_TRACKING_HOURS. */
    public function scopeTrackingStale(Builder $query): Builder
    {
        $cut = now()->subHours(self::STALE_TRACKING_HOURS);

        return $query->where('state', self::SHIPPED)->whereNull('final_at')->whereNotNull('awb')->whereNull('untrackable_at')
            ->whereRaw('coalesce(tracked_at, awb_notified_at, updated_at) < ?', [$cut]);
    }

    /** Tabs of the Pengiriman menu. */
    public const TABS = [
        'awaiting' => 'Menunggu resi',
        'balance' => 'Menunggu saldo',
        'unprinted' => 'Belum dicetak',
        'printed' => 'Sudah dicetak, menunggu dijemput',
        'pickup_failed' => 'Gagal dijemput',
        'transit' => 'Dalam perjalanan',
        'delivery_failed' => 'Gagal antar',
        'action' => 'Perlu tindakan',
        'done' => 'Selesai',
        'cancelled' => 'Dibatalkan',
    ];

    /**
     * The status cards of the Pengiriman page (Prompt BC): every parcel is in exactly one of them, so together they
     * add up to the "Semua" tab. "action" (Perlu tindakan) holds what no other card describes (a label that could
     * not be fetched, a parcel without resi or status that does not fit), so it is not listed here.
     */
    public const CARD_TABS = [
        'needs_awb', 'balance', 'unprinted', 'printed', 'pickup_failed', 'shipping', 'out_for_delivery',
        'delivery_failed', 'returning', 'returned', 'done', 'cancelled',
    ];

    /** The parcels of one tab of the Pengiriman menu. */
    public function scopeTab(Builder $query, string $tab): Builder
    {
        $waiting = fn (Builder $q) => $q->where('state', self::SHIPPED)->whereNotNull('awb')->whereNull('final_at')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', ShipmentStatus::AWB_CREATED));
        // A parcel the courier has, not finished yet, with one of these courier statuses.
        $moving = fn (Builder $q, array $statuses) => $q->where('state', self::SHIPPED)->whereNull('final_at')->whereIn('status', $statuses);

        return match ($tab) {
            // The cards (CARD_TABS): one parcel, one card.
            'needs_awb' => $query->whereIn('state', [self::PENDING, self::ORDERED, self::FAILED])
                // Not "Menunggu saldo" (the exact opposite of 'balance' below).
                ->where(fn ($q) => $q->where('state', self::FAILED)->orWhereNull('balance_wait_at')->orWhereNotNull('awb')),
            'balance' => $query->whereIn('state', [self::PENDING, self::ORDERED])->whereNotNull('balance_wait_at')->whereNull('awb'),
            'unprinted' => $waiting($query)->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', self::MANUAL))
                ->whereNull('printed_at')->where(fn ($q) => $q->whereNotNull('label_path')->orWhereNull('label_failed_at')),
            'printed' => $waiting($query)->where(fn ($q) => $q->whereNotNull('printed_at')->orWhere('source', self::MANUAL)),
            'pickup_failed' => $moving($query, [ShipmentStatus::PICKUP_FAILED]),
            'shipping' => $moving($query, [ShipmentStatus::PICKED_UP, ShipmentStatus::IN_TRANSIT]),
            'out_for_delivery' => $moving($query, [ShipmentStatus::OUT_FOR_DELIVERY]),
            // A failed delivery that is not (yet) on its way back; a return in transit is 'returning'.
            'delivery_failed' => $moving($query, [ShipmentStatus::DELIVERY_FAILED]),
            'returning' => $moving($query, [ShipmentStatus::RETURNING]),
            'returned' => $query->where('state', self::SHIPPED)->where('status', ShipmentStatus::RETURNED),
            'done' => $query->where('state', self::SHIPPED)->where('status', ShipmentStatus::DELIVERED),
            'cancelled' => $query->where(fn ($q) => $q->where('state', self::CANCELLED)
                ->orWhere(fn ($q) => $q->where('state', self::SHIPPED)->where('status', ShipmentStatus::CANCELLED))),
            // Everything no other card holds.
            'action' => $query->whereNotIn('shipments.id', static::query()->withoutGlobalScopes()->select('shipments.id')
                ->where(function (Builder $q) {
                    foreach (self::CARD_TABS as $card) {
                        $q->orWhere(fn (Builder $q) => $q->tab($card));
                    }
                })),
            // Older tabs and short tabs (not cards): they may overlap the cards.
            'transit' => $moving($query, [ShipmentStatus::PICKED_UP, ShipmentStatus::IN_TRANSIT, ShipmentStatus::OUT_FOR_DELIVERY]),
            'awaiting' => $query->whereIn('state', [self::PENDING, self::ORDERED])->whereNull('error'),
            'returns' => $query->whereIn('status', [ShipmentStatus::RETURNING, ShipmentStatus::RETURNED]),
            'ongoing' => $query->where('state', '!=', self::CANCELLED)->whereNull('final_at'),
            'finished' => $query->where(fn ($q) => $q->where('state', self::CANCELLED)->orWhereNotNull('final_at')),
            default => $query,
        };
    }

    /**
     * Everything a person has to act on: refused or stuck resi, a courier status of ShipmentStatus::ACTION (failed
     * pickups included), a label that could not be fetched. The shipping summary, daily report and their warnings
     * count this. The "Perlu tindakan" card of the Pengiriman page is narrower: only what no other card holds.
     */
    public function scopeActionNeeded(Builder $query): Builder
    {
        return $query->whereNull('balance_wait_at')->where(fn ($q) => $q->where('state', self::FAILED)
            ->orWhere(fn ($q) => $q->whereIn('state', [self::PENDING, self::ORDERED])->whereNotNull('error'))
            ->orWhereIn('status', ShipmentStatus::ACTION)
            ->orWhere(fn ($q) => $q->where('state', self::SHIPPED)->whereNull('printed_at')->whereNull('label_path')->whereNotNull('label_failed_at')));
    }

    /** Failed or returning parcels CS can still act on with the courier (follow-up, "Salin data untuk kurir"). */
    public const DELIVERY_FAILED_TAB = [ShipmentStatus::DELIVERY_FAILED, ShipmentStatus::RETURNING];

    /** Failed deliveries, the oldest failure first. */
    public function scopeOldestDeliveryFailure(Builder $query): Builder
    {
        return $query->orderBy('delivery_failed_at')->orderBy('id');
    }

    /** Failed pickups, the oldest failure first. */
    public function scopeOldestPickupFailure(Builder $query): Builder
    {
        return $query->orderBy('pickup_failed_at')->orderBy('id');
    }

    /** The newest active (not cancelled or failed) parcel of a lead. */
    public static function latestFor(Lead $lead): ?self
    {
        return static::query()->where('lead_id', $lead->getKey())->whereNotIn('state', [self::CANCELLED, self::FAILED])->latest('id')->first();
    }
}
