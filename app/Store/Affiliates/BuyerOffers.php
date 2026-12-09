<?php

namespace App\Store\Affiliates;

use App\Actions\SendWhatsAppMessage;
use App\Billing\PlanLimits;
use App\Enums\MessageStatus;
use App\Enums\Role;
use App\Enums\StageType;
use App\Enums\WaChannelType;
use App\Models\Affiliate;
use App\Models\AffiliateOffer;
use App\Models\AffiliateProgram;
use App\Models\AiDraft;
use App\Models\Lead;
use App\Models\ParcelFollowUp;
use App\Models\Shipment;
use App\Models\Store;
use App\Models\StoreOrder;
use App\Models\Tenant;
use App\Models\WaChannel;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Reviews\ReviewText;
use App\Shipping\Carriers\ShipmentStatus;
use App\Store\OrderGuard;
use App\Support\CurrentTenant;
use App\Support\PhoneNumber;
use App\WhatsApp\RouteSelector;
use App\WhatsApp\WhatsAppException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * "Tawarkan afiliasi ke pembeli" (Prompt BA): one WhatsApp message, once per number for life, inviting a buyer whose
 * parcel arrived to the affiliate programme. Only while the programme is live (switched on, numbers saved, store on)
 * and the agency's own switch is on (OfferSettings, off by default).
 *
 * Who: a parcel DELIVERED at least N days ago (and at most LOOKBACK_DAYS), on a lead that is not cancelled, with no
 * failed delivery, return or parcel follow-up, no open complaint or CS handoff in the last 14 days, a valid number
 * that was never offered, is no affiliate, never wrote STOP, and got no other message from the shop in the last 24
 * hours. When: Monday to Saturday 08.00-20.00 agency time, one message per run and GAP_MINUTES apart, at most the
 * daily limit; the rest waits for the next day. How: only on the gateway number the chat would use (no other
 * number, no official number, no introduction message); without a connected gateway nothing is sent.
 *
 * Nothing else changes: no new lead, no stage move, no conversion event. Each offer is one affiliate_offers row
 * (number hashed, time, result), never the text. A reply STOP (or berhenti, jangan kirim, tidak mau, unsubscribe)
 * is recorded and never answered by the AI; other replies get the AI's usual answer, which may only use the
 * programme's saved numbers (App\Ai\AffiliateFacts).
 */
class BuyerOffers
{
    public const ORIGIN = 'affiliate_offer';

    public const QUIET_DAYS = 14;

    /** At most this many parcels looked at per run. */
    private const SCAN = 400;

    /** A short message that refuses: "STOP", "berhenti kak", "jangan kirim lagi", "tidak mau", "unsubscribe". */
    private const STOP = '/^\s*(?:stop|setop|berhenti|unsubscribe|unsub|jangan\s+(?:di)?kirim(?:i)?|(?:tidak|tdk|gak|ga|gk|nggak|ngga|enggak)\s+mau)(?:\s+[\p{L}]+){0,3}\s*[.!🙏]*\s*$/iu';

    /** Complaint words the Inbox and the handoff to CS already use (App\Ai\HandoffRules). */
    private const COMPLAINT = '/(?<![\p{L}])(?:komplain|komplen|keluhan|kecewa|refund|pengembalian dana|penipuan|retur)(?![\p{L}])/iu';

    public function __construct(private CurrentTenant $current, private RouteSelector $routes, private SendWhatsAppMessage $send) {}

    public static function stopWords(string $text): bool
    {
        return preg_match(self::STOP, $text) === 1;
    }

    public static function hash(?string $phone): ?string
    {
        $phone = PhoneNumber::normalize($phone);

        return $phone === null ? null : OrderGuard::hash($phone);
    }

    // ---- The scheduled run ----------------------------------------------------------------------------------------

    /** @return array{sent: int, failed: int, waiting: ?string} */
    public function run(Tenant $tenant, ?Carbon $now = null): array
    {
        return $this->current->run($tenant, function () use ($tenant, $now) {
            $now ??= now();
            $result = ['sent' => 0, 'failed' => 0, 'waiting' => null];
            $program = AffiliateProgram::live();
            $offer = OfferSettings::of($program);

            if ($program === null || ! $offer->enabled || PlanLimits::for($tenant)->readOnly()) {
                return $result;
            }

            if (self::range($program->settings()) === null || Store::current()?->url('afiliasi') === null) {
                return ['waiting' => 'komisi produk belum disimpan'] + $result;
            }

            $local = $now->copy()->timezone($this->timezone());

            if (! in_array($local->dayOfWeekIso, OfferSettings::DAYS, true) || $local->hour < OfferSettings::FROM_HOUR || $local->hour >= OfferSettings::UNTIL_HOUR) {
                return ['waiting' => 'di luar jam kirim'] + $result;
            }

            $today = AffiliateOffer::query()->whereIn('status', [AffiliateOffer::SENT, AffiliateOffer::FAILED])->whereNotNull('offered_at')
                ->where('offered_at', '>=', $local->copy()->startOfDay()->utc());

            if ((clone $today)->count() >= $offer->dailyLimit) {
                return ['waiting' => 'batas harian tercapai'] + $result;
            }

            $last = (clone $today)->max('offered_at');

            if ($last !== null && Carbon::parse($last)->gt($now->copy()->subMinutes(OfferSettings::GAP_MINUTES))) {
                return ['waiting' => 'jeda antar pesan'] + $result;
            }

            if (! WaChannel::query()->connected()->ofType(WaChannelType::Gateway)->exists()) {
                return ['waiting' => 'nomor gateway tidak tersambung'] + $result;
            }

            foreach ($this->queue($offer, $now) as $shipment) {
                $sent = $this->deliver($shipment, $program, $offer);

                if ($sent !== null) {
                    $result[$sent ? 'sent' : 'failed']++;

                    break;
                }
            }

            return $result;
        });
    }

    /**
     * Delivered parcels waiting for their offer, oldest delivery first, each number once.
     *
     * @return iterable<int, Shipment>
     */
    public function queue(OfferSettings $offer, ?Carbon $now = null): iterable
    {
        $now ??= now();
        $seen = [];
        $shipments = Shipment::query()->where('status', ShipmentStatus::DELIVERED)->whereNotNull('lead_id')->whereNotNull('final_at')
            ->whereBetween('final_at', [$now->copy()->subDays(OfferSettings::LOOKBACK_DAYS), $now->copy()->subDays($offer->daysAfter)])
            ->with('lead.stage')->orderBy('final_at')->orderBy('id')->limit(self::SCAN)->get();

        foreach ($shipments as $shipment) {
            $hash = self::hash($shipment->lead?->phone);

            if ($hash === null || isset($seen[$hash])) {
                continue;
            }

            $seen[$hash] = true;

            if ($this->why($shipment, $now) === null) {
                yield $shipment;
            }
        }
    }

    /** Why this parcel's buyer is not offered now, or null when they may be. */
    public function why(Shipment $shipment, ?Carbon $now = null): ?string
    {
        $now ??= now();
        $lead = $shipment->lead;

        if ($lead === null || $lead->trashed()) {
            return 'lead dihapus';
        }

        $phone = PhoneNumber::normalize($lead->phone);

        if (PhoneNumber::whatsapp($lead->phone) === null || $phone === null) {
            return 'nomor WhatsApp tidak valid';
        }

        $hash = OrderGuard::hash($phone);

        if (AffiliateOffer::query()->where('phone_hash', $hash)->exists()) {
            return 'sudah pernah ditawari atau menolak';
        }

        if (Affiliate::query()->where('phone_hash', $hash)->exists()) {
            return 'sudah menjadi afiliasi';
        }

        if ($lead->stage?->type === StageType::Lost || StoreOrder::query()->where('lead_id', $lead->getKey())->where('status', StoreOrder::CANCELLED)->exists()) {
            return 'pesanan dibatalkan';
        }

        $problem = collect((array) $shipment->events)->contains(fn ($e) => in_array($e['status'] ?? null, Shipment::DELIVERY_PROBLEM, true))
            || filled($shipment->return_cause)
            || Shipment::query()->where('lead_id', $lead->getKey())->where(fn ($q) => $q->whereIn('status', Shipment::DELIVERY_PROBLEM)->orWhereNotNull('delivery_failed_at')->orWhereNotNull('return_cause'))->exists()
            || ParcelFollowUp::query()->where('lead_id', $lead->getKey())->exists();

        if ($problem) {
            return 'ada gagal antar atau retur';
        }

        $conversations = WaConversation::query()->where(fn ($q) => $q->where('lead_id', $lead->getKey())->orWhere('phone', $phone))->get();
        $ids = $conversations->modelKeys();

        if ($conversations->contains(fn (WaConversation $c) => $c->aiPaused())) {
            return 'chat sedang ditangani CS';
        }

        if ($ids === []) {
            return null;
        }

        $since = $now->copy()->subDays(self::QUIET_DAYS);

        if (AiDraft::query()->whereIn('conversation_id', $ids)->where('status', AiDraft::HANDOFF)->where('created_at', '>=', $since)->exists()) {
            return 'chat diserahkan ke CS';
        }

        $deliveredFrom = $shipment->final_at->copy()->subDay();
        $inbound = WaMessage::query()->whereIn('conversation_id', $ids)->where('direction', 'in')->where('type', 'text')->get(['body', 'sent_at']);

        foreach ($inbound as $message) {
            $text = trim((string) $message->body);

            if (self::stopWords($text)) {
                return 'pembeli pernah meminta berhenti';
            }

            if ($message->sent_at !== null && $message->sent_at->gte($since)
                && (preg_match(self::COMPLAINT, $text) === 1 || ($message->sent_at->gte($deliveredFrom) && ReviewText::complaint($text)))) {
                return 'ada keluhan dalam '.self::QUIET_DAYS.' hari terakhir';
            }
        }

        if (WaMessage::query()->whereIn('conversation_id', $ids)->where('direction', 'out')->where('status', '!=', MessageStatus::Failed)
            ->where('sent_at', '>', $now->copy()->subDay())->exists()) {
            return 'ada pesan toko lain dalam 24 jam';
        }

        return null;
    }

    /** @return bool|null true sent, false failed (recorded, never tried again), null skipped for now */
    private function deliver(Shipment $shipment, AffiliateProgram $program, OfferSettings $offer): ?bool
    {
        $lead = $shipment->lead;
        $phone = (string) PhoneNumber::normalize($lead->phone);
        $conversation = WaConversation::query()->firstOrCreate(['lead_id' => $lead->getKey()], ['phone' => $phone]);
        $decision = $this->routes->decide($conversation);
        $actor = $lead->owner ?? $this->current->get()?->activeUsers()->wherePivot('role', Role::Admin->value)->first();

        // Only the gateway number the chat already uses; an official number or a paid template is never used.
        if (! $decision->isGateway() || $decision->channel === null || $actor === null) {
            return null;
        }

        try {
            $row = AffiliateOffer::query()->create([
                'phone_hash' => OrderGuard::hash($phone), 'lead_id' => $lead->getKey(), 'shipment_id' => $shipment->getKey(),
                'status' => AffiliateOffer::FAILED, 'result' => 'sedang dikirim', 'offered_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        try {
            $message = $this->send->from(self::ORIGIN)($conversation, $actor, $this->text($program, $offer, $lead));
            $ok = $message->status !== MessageStatus::Failed;
            $result = $ok ? 'terkirim lewat '.($message->channel?->name ?: 'gateway') : mb_substr('gagal: '.(string) $message->error, 0, 200);
        } catch (WhatsAppException|Throwable $e) {
            $ok = false;
            $result = mb_substr('gagal: '.$e->getMessage(), 0, 200);
        }

        $row->forceFill(['status' => $ok ? AffiliateOffer::SENT : AffiliateOffer::FAILED, 'result' => $result])->save();

        return $ok;
    }

    /** The owner's text with the buyer's first name, the saved commission range and the store's /afiliasi page. */
    public function text(AffiliateProgram $program, OfferSettings $offer, ?Lead $lead): string
    {
        [$low, $high] = self::range($program->settings()) ?? [0, 0];
        $rp = fn (int $n) => number_format($n, 0, ',', '.');
        $name = trim(explode(' ', trim((string) $lead?->name))[0] ?? '');
        $name = preg_match('/^[\p{L}\'.-]{2,20}$/u', $name) === 1 ? mb_convert_case($name, MB_CASE_TITLE) : '';

        $text = strtr($offer->text, [
            '{nama}' => $name, '{komisi_terendah}' => $rp($low), '{komisi_tertinggi}' => $rp($high), '{tautan}' => (string) Store::current()?->url('afiliasi'),
        ]);

        return trim((string) preg_replace('/[ \t]+([,.!?])/u', '$1', $text));
    }

    /** @return array{0: int, 1: int}|null the lowest commission per package and the highest with the top tier, or null when none is saved */
    public static function range(ProgramSettings $settings): ?array
    {
        $commissions = $settings->commissions();

        if ($commissions === []) {
            return null;
        }

        $top = max(array_column($settings->tiers(), 'extra') ?: [0]);

        return [min($commissions), max($commissions) + $top];
    }

    // ---- Replies -------------------------------------------------------------------------------------------------

    /** A buyer's STOP: never offered again (also when the switch is on and no offer was sent yet), with a note. */
    public function inbound(Lead $lead, WaMessage $message): void
    {
        if ($message->direction !== 'in' || $message->type !== 'text' || ! self::stopWords((string) $message->body)) {
            return;
        }

        $hash = self::hash($message->conversation?->phone ?? $lead->phone);

        if ($hash === null) {
            return;
        }

        $row = AffiliateOffer::query()->where('phone_hash', $hash)->first();

        if ($row === null && ! OfferSettings::of(AffiliateProgram::query()->first())->enabled) {
            return;
        }

        if ($row?->opted_out_at !== null) {
            return;
        }

        // The answer to the offer itself: the offer is the shop's last message in this chat.
        $answering = $row?->status === AffiliateOffer::SENT && WaMessage::query()->where('conversation_id', $message->conversation_id)
            ->where('direction', 'out')->where('id', '<', $message->getKey())->latest('id')->value('origin') === self::ORIGIN;

        $values = ['opted_out_at' => now(), 'opt_out_message_id' => $answering ? $message->getKey() : null];
        $row === null
            ? AffiliateOffer::query()->create(['phone_hash' => $hash, 'lead_id' => $lead->getKey(), 'status' => AffiliateOffer::OPTED_OUT, 'result' => 'pembeli meminta berhenti'] + $values)
            : $row->forceFill($values)->save();

        $lead->activities()->create(['type' => 'note', 'body' => 'Pembeli meminta berhenti: tidak akan ditawari program afiliasi lagi.']);
    }

    /** The buyer's STOP to the offer gets no AI reply. */
    public static function silences(WaMessage $message): bool
    {
        return $message->direction === 'in' && AffiliateOffer::query()->where('opt_out_message_id', $message->getKey())->exists();
    }

    // ---- Summary -------------------------------------------------------------------------------------------------

    /** @return array{sent: int, joined: int, stopped: int, failed: int, today: int} */
    public static function stats(?Carbon $now = null): array
    {
        $now ??= now();
        $tz = app(CurrentTenant::class)->get()?->timezone ?: 'Asia/Jakarta';
        $sent = AffiliateOffer::query()->where('status', AffiliateOffer::SENT);
        $joined = (clone $sent)->whereExists(fn ($q) => $q->selectRaw('1')->from('affiliates')->whereColumn('affiliates.tenant_id', 'affiliate_offers.tenant_id')
            ->whereColumn('affiliates.phone_hash', 'affiliate_offers.phone_hash')->whereColumn('affiliates.created_at', '>=', 'affiliate_offers.offered_at'))->count();

        return [
            'sent' => (clone $sent)->count(),
            'joined' => $joined,
            'stopped' => AffiliateOffer::query()->whereNotNull('opted_out_at')->count(),
            'failed' => AffiliateOffer::query()->where('status', AffiliateOffer::FAILED)->count(),
            'today' => AffiliateOffer::query()->whereIn('status', [AffiliateOffer::SENT, AffiliateOffer::FAILED])
                ->where('offered_at', '>=', $now->copy()->timezone($tz)->startOfDay()->utc())->count(),
        ];
    }

    private function timezone(): string
    {
        return $this->current->get()?->timezone ?: 'Asia/Jakarta';
    }
}
