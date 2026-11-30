<?php

namespace App\Ai;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use App\Models\WaConversation;

/**
 * A shop order the AI handed to CS because the shipping cost or the destination could not be settled (Prompt AB,
 * 30-11-2026, lead #1251): activity cs_hold. The "ongkir sedang dicek" reply goes out at most once per handover
 * (activity shipping_check_sent); a second shipping handoff in it is silent. The handover ends when the admin writes
 * the order's details (App\Ai\AdminFacts), or the order is recorded or closed after it.
 *
 * Since Prompt AD the AI no longer keeps out of the chat while CS handles it: the usual agent pause applies, and
 * the admin's details are the order's facts (App\Ai\AdminFacts). "Serahkan kembali ke AI" (activity
 * cs_hold_released) is only left for a possible duplicate (App\Ai\DuplicateOrder).
 *
 * State lives in lead activities only: no migration. Must run inside the tenant.
 */
final class CsHold
{
    public const OPENED = 'cs_hold';

    public const RELEASED = 'cs_hold_released';

    public const CHECK_SENT = 'shipping_check_sent';

    /** The AI handed the order to CS over shipping. A handover that is still open is kept, never opened twice. */
    public static function open(Lead $lead, string $reason): LeadActivity
    {
        if (($open = self::active($lead)) !== null) {
            return $open;
        }

        return $lead->activities()->create(['type' => self::OPENED, 'body' => 'Pesanan diserahkan ke CS: '.$reason.'. "Ongkir sedang dicek" dikirim paling banyak sekali sampai admin menulis rincian.',
            'meta' => ['kind' => 'shipping', 'reason' => mb_substr($reason, 0, 200)]]);
    }

    /** The handover over shipping that is still open: no admin details, recorded or closed order since. */
    public static function active(Lead $lead): ?LeadActivity
    {
        if ($lead->getKey() === null) {
            return null;
        }

        $opened = LeadActivity::query()->where('lead_id', $lead->getKey())->where('type', self::OPENED)->latest('id')->first();

        if ($opened === null) {
            return null;
        }

        AdminFacts::sync($lead);

        if (LeadActivity::query()->where('lead_id', $lead->getKey())->whereIn('type', [AdminFacts::SET, 'order_recorded'])->where('id', '>', $opened->getKey())->exists()) {
            return null;
        }

        $closed = ClosedOrder::closedAt($lead);

        return $closed !== null && $closed->greaterThanOrEqualTo($opened->created_at) ? null : $opened;
    }

    /** The "ongkir sedang dicek" reply may still go out in this handover (once per handover, whoever asks for it). */
    public static function checkAllowed(Lead $lead): bool
    {
        $open = self::active($lead);

        if ($open === null) {
            return true;
        }

        return ! LeadActivity::query()->where('lead_id', $lead->getKey())->where('type', self::CHECK_SENT)->where('id', '>', $open->getKey())->exists();
    }

    public static function checkSent(Lead $lead): void
    {
        $lead->activities()->create(['type' => self::CHECK_SENT, 'body' => 'Pembeli diberi tahu ongkir sedang dicek (sekali untuk serah-terima ini).']);
    }

    /** "Serahkan kembali ke AI" on a possible duplicate: the AI goes on from the next message, the agent pause ends too. */
    public static function release(Lead $lead, ?User $by = null): void
    {
        $lead->activities()->create(['user_id' => $by?->getKey(), 'type' => self::RELEASED,
            'body' => 'Chat diserahkan kembali ke AI'.($by ? ' oleh '.$by->name : '').'.']);
        WaConversation::query()->where('lead_id', $lead->getKey())->update(['ai_paused_until' => null]);
    }
}
