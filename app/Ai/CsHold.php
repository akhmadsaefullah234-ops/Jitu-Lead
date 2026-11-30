<?php

namespace App\Ai;

use App\Automation\RetailStages;
use App\Leads\ChatShippingDetails;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Push\Alerts;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Throwable;

/**
 * A shop order CS has taken over (Prompt AB, 30-11-2026, lead #1251). Two ways it starts:
 * - the AI handed the chat to CS because the shipping cost or the destination could not be settled (activity
 *   cs_hold); from the first message a person sends after that, the AI sends nothing for the order;
 * - a person wrote the order's details with a total themselves ("Total Rp213.000"); from that message on.
 *
 * While it holds, a buyer's "iya sudah sesuai" gets no AI reply: the lead is marked "Pembeli menyetujui, catat
 * pesanan" (activity cs_order_agreed, with the total read from CS's message when it is clear) and CS is notified.
 * It ends when CS presses "Serahkan kembali ke AI" (cs_hold_released), when the order was closed and a new order
 * started after it, or when nothing happened in it for "Batas CS menangani pesanan" (Arahan AI, 24 hours unless set).
 * The "ongkir sedang dicek" reply goes out at most once per hold (activity shipping_check_sent).
 *
 * State lives in lead activities only: no migration. Must run inside the tenant.
 */
final class CsHold
{
    public const OPENED = 'cs_hold';

    public const RELEASED = 'cs_hold_released';

    public const CHECK_SENT = 'shipping_check_sent';

    public const AGREED = 'cs_order_agreed';

    public const SHIPPING = 'shipping';

    public const DETAILS = 'cs_detail';

    public const AGREED_LABEL = 'Pembeli menyetujui, catat pesanan';

    /** The reason on the Inbox card while the AI keeps out. */
    public const HELD_REASON = 'CS sedang menangani pesanan ini, AI tidak membalas. Tekan "Serahkan kembali ke AI" bila AI boleh melanjutkan';

    /** Origins of what a person sent: the Inbox (agent) or WhatsApp on the phone (from_phone). */
    private const PERSON_ORIGIN = 'agent';

    /** Hours a hold lasts after its last step unless the agency set another (Arahan AI). */
    public const DEFAULT_HOURS = 24;

    public const MAX_HOURS = 168;

    /** The AI handed the order to CS over shipping. A hold that is still open is kept, never opened twice. */
    public static function open(Lead $lead, string $reason): LeadActivity
    {
        if (($hold = self::current($lead)) !== null && $hold['kind'] === self::SHIPPING && $hold['activity'] !== null) {
            return $hold['activity'];
        }

        return $lead->activities()->create(['type' => self::OPENED, 'body' => 'Pesanan diserahkan ke CS: '.$reason.'. AI diam setelah CS membalas, sampai CS menyerahkan kembali ke AI.',
            'meta' => ['kind' => self::SHIPPING, 'reason' => mb_substr($reason, 0, 200)]]);
    }

    /** The "ongkir sedang dicek" reply may still go out in this hold (once per hold, whoever asks for it). */
    public static function checkAllowed(Lead $lead): bool
    {
        $hold = self::current($lead);

        if ($hold === null || $hold['activity'] === null) {
            return true;
        }

        return ! LeadActivity::query()->where('lead_id', $lead->getKey())->where('type', self::CHECK_SENT)->where('id', '>', $hold['activity']->getKey())->exists();
    }

    public static function checkSent(Lead $lead): void
    {
        $lead->activities()->create(['type' => self::CHECK_SENT, 'body' => 'Pembeli diberi tahu ongkir sedang dicek (sekali untuk serah-terima ini).']);
    }

    /**
     * The hold the lead is in, or null. locked: a person has answered in it, so the AI sends nothing.
     *
     * @return array{kind: string, locked: bool, since: CarbonInterface, until: CarbonImmutable, activity: ?LeadActivity, message: ?WaMessage}|null
     */
    public static function current(Lead $lead, ?string $text = null, ?CarbonInterface $now = null): ?array
    {
        if ($lead->getKey() === null) {
            return null;
        }

        $now ??= now();
        $activities = LeadActivity::query()->where('lead_id', $lead->getKey());
        $released = (clone $activities)->where('type', self::RELEASED)->latest('id')->first();
        $opened = (clone $activities)->where('type', self::OPENED)->when($released, fn ($q) => $q->where('id', '>', $released->getKey()))->latest('id')->first();
        $people = self::personMessages($lead, $released?->created_at);
        $detail = $people->reverse()->first(fn (WaMessage $m) => CsDetails::total((string) $m->body) !== null);

        if ($opened !== null) {
            $since = $opened->created_at;
            $answered = $people->filter(fn (WaMessage $m) => self::at($m)->greaterThanOrEqualTo($since));
            $hold = ['kind' => self::SHIPPING, 'locked' => $answered->isNotEmpty(), 'since' => $since, 'activity' => $opened, 'message' => $answered->last()];
        } elseif ($detail !== null) {
            $hold = ['kind' => self::DETAILS, 'locked' => true, 'since' => self::at($detail), 'activity' => null, 'message' => $detail];
        } else {
            return null;
        }

        $last = $people->filter(fn (WaMessage $m) => self::at($m)->greaterThanOrEqualTo($hold['since']))->map(fn (WaMessage $m) => self::at($m))->push($hold['since'])->max();
        $hold['until'] = CarbonImmutable::parse($last)->addHours(self::hours($lead));

        if ($now->greaterThan($hold['until']) || self::newOrderAfter($lead, $hold['since'], $text)) {
            return null;
        }

        return $hold;
    }

    /** The AI keeps out of the order now: a person answered in the hold. */
    public static function locked(Lead $lead, ?string $text = null): ?array
    {
        $hold = self::current($lead, $text);

        return $hold !== null && $hold['locked'] ? $hold : null;
    }

    /** "Serahkan kembali ke AI": the hold ends and the agent pause too, so the next message is the AI's again. */
    public static function release(Lead $lead, ?User $by = null): void
    {
        $lead->activities()->create(['user_id' => $by?->getKey(), 'type' => self::RELEASED,
            'body' => 'Chat diserahkan kembali ke AI'.($by ? ' oleh '.$by->name : '').'.']);
        WaConversation::query()->where('lead_id', $lead->getKey())->update(['ai_paused_until' => null]);
    }

    /**
     * The buyer agreed to what CS wrote: no AI reply, the lead is marked and CS is told. The total (and shipping)
     * read from CS's message, when clear, is kept as the suggestion for the order and resi forms.
     */
    public static function agreed(Lead $lead, WaMessage $inbound, array $hold): LeadActivity
    {
        $read = CsDetails::read((string) ($hold['message']?->body ?? ''));
        $activity = $lead->activities()->create(['type' => self::AGREED,
            'body' => self::AGREED_LABEL.': pembeli membalas "'.mb_substr(trim((string) $inbound->body), 0, 80).'" atas rincian dari CS'
                .($read['total'] !== null ? ' (total '.self::rupiah($read['total']).')' : '').'. AI tidak membalas; CS yang mencatat pesanan.',
            'meta' => array_filter(['message_id' => $inbound->getKey(), 'cs_message_id' => $hold['message']?->getKey(), 'total' => $read['total'], 'ongkir' => $read['ongkir'], 'diskon' => $read['diskon']], fn ($v) => $v !== null)]);

        try {
            app(Alerts::class)->buyerAgreed($lead, $read['total']);
        } catch (Throwable $e) {
            report($e);
        }

        return $activity;
    }

    /**
     * A buyer's yes to CS's details: "iya sudah sesuai", "Iyah kak", "ok lanjut". The COD check's wider yes
     * (App\Ai\CodCheck::agrees), with "iyah", "iyaa", "yoi" read as "iya".
     */
    public static function agrees(string $text): bool
    {
        $text = (string) preg_replace(['/\biy+a+h+\b/iu', '/\biy+a+\b/iu', '/\byo+i+\b/iu'], 'iya', trim($text));

        return CodCheck::agrees($text);
    }

    /**
     * The suggestion an agreed order leaves for the forms: the total and shipping from CS's message, while the
     * order is not recorded or linked since. Null when there is none.
     *
     * @return array{total?: int, ongkir?: int, diskon?: int}|null
     */
    public static function suggestion(Lead $lead): ?array
    {
        $agreed = LeadActivity::query()->where('lead_id', $lead->getKey())->where('type', self::AGREED)->latest('id')->first();

        if ($agreed === null || self::recordedAfter($lead, $agreed)) {
            return null;
        }

        return array_intersect_key((array) $agreed->meta, array_flip(['total', 'ongkir', 'diskon']));
    }

    /** Leads (of the given ids) whose buyer agreed and whose order nobody recorded yet: the Inbox mark. */
    public static function waitingRecord(Collection $leadIds): array
    {
        $ids = $leadIds->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $agreed = LeadActivity::query()->whereIn('lead_id', $ids)->where('type', self::AGREED)->selectRaw('lead_id, max(id) as id')->groupBy('lead_id')->pluck('id', 'lead_id');
        $marks = [];

        foreach ($agreed as $leadId => $id) {
            $lead = Lead::query()->find($leadId);
            $activity = LeadActivity::query()->find($id);

            if ($lead !== null && $activity !== null && ! self::recordedAfter($lead, $activity)) {
                $marks[(int) $leadId] = self::AGREED_LABEL;
            }
        }

        return $marks;
    }

    /** Hours a hold lasts (Arahan AI > Batas CS menangani pesanan). */
    public static function hours(Lead $lead): int
    {
        return AiSettings::of($lead->tenant)->csHoldHours();
    }

    /** The order was recorded, or a parcel linked or booked, after the activity. */
    private static function recordedAfter(Lead $lead, LeadActivity $activity): bool
    {
        if (LeadActivity::query()->where('lead_id', $lead->getKey())->where('type', 'order_recorded')->where('id', '>', $activity->getKey())->exists()) {
            return true;
        }

        $closed = ClosedOrder::closedAt($lead);

        return $closed !== null && $closed->greaterThanOrEqualTo($activity->created_at);
    }

    /**
     * The order in the hold was closed after it began and a new one started: a new draft order, or the buyer
     * sending a form's order message ("Halo admin, saya … mau order …"), or the previous order ended.
     */
    private static function newOrderAfter(Lead $lead, CarbonInterface $since, ?string $text): bool
    {
        $closed = ClosedOrder::closedAt($lead);
        $lead->loadMissing('stage');
        $key = (new RetailStages)->keyOf($lead->stage);
        $ended = in_array($key, [RetailStages::DONE, RetailStages::CANCELLED], true) && $lead->stage_entered_at !== null && $lead->stage_entered_at->greaterThanOrEqualTo($since);

        if (($closed === null || $closed->lessThan($since)) && ! $ended) {
            return false;
        }

        if (ClosedOrder::newOrderStarted($lead)) {
            return true;
        }

        return $text !== null && $text !== '' && app(ChatShippingDetails::class)->fromForm($text);
    }

    /** @return Collection<int, WaMessage> what people sent in the lead's chat, oldest first */
    private static function personMessages(Lead $lead, ?CarbonInterface $after): Collection
    {
        $conversation = WaConversation::query()->where('lead_id', $lead->getKey())->first();

        if ($conversation === null) {
            return collect();
        }

        return WaMessage::query()->where('conversation_id', $conversation->getKey())->where('direction', 'out')
            ->where(fn ($q) => $q->where('origin', self::PERSON_ORIGIN)->orWhere('from_phone', true))
            ->when($after, fn ($q) => $q->where('created_at', '>', $after))
            ->orderByDesc('id')->limit(200)->get()->reverse()->values();
    }

    private static function at(WaMessage $message): CarbonInterface
    {
        return $message->created_at;
    }

    private static function rupiah(int $value): string
    {
        return 'Rp'.number_format($value, 0, ',', '.');
    }
}
