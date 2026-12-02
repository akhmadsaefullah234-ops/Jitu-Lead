<?php

namespace App\Ai;

use App\Models\LeadActivity;
use App\Models\Tenant;
use App\Models\WaConversation;
use App\Models\WaMessage;
use Illuminate\Support\Facades\Cache;

/**
 * The system's own reply to a buyer's transfer proof (Prompt AO part 2, leads #1280 and #1291): once per proof, never
 * the model's words, never "lunas", "diterima" or an amount. "Pembayaran diterima" stays with an admin.
 *
 * A proof is a picture or PDF that Otomatisasi tahap flagged ("Bukti transfer masuk, perlu dicek", activity
 * payment_proof with the message's id). The picture's own AI run sends the reply; a text the buyer sends within
 * TOGETHER seconds of the picture ("lupa ngirim semalam") is the same event: one reply between them. While an agent
 * is replying (the agent's pause) nothing is sent; the flag and the notifications still go out.
 */
final class PaymentProofReply
{
    public const DEFAULT = 'Terima kasih kak, bukti transfernya sudah kami terima. Admin kami mengecek dulu, setelah itu pesanan langsung dikemas 🙏';

    /** Seconds between the picture and the buyer's text that make them one event. */
    public const TOGETHER = 60;

    /** Otomatisasi tahap flagged this message (a picture or PDF) as a transfer proof. */
    public static function flagged(WaMessage $message): bool
    {
        $lead = $message->conversation?->lead_id;

        return $lead !== null && LeadActivity::query()->where('lead_id', $lead)->where('type', 'payment_proof')
            ->whereRaw("meta->>'message_id' = ?", [(string) $message->getKey()])->exists();
    }

    /**
     * The proof sent just before this text, within TOGETHER seconds, or null.
     */
    public static function justBefore(WaConversation $conversation, WaMessage $text): ?WaMessage
    {
        $proof = WaMessage::query()->where('conversation_id', $conversation->getKey())->where('direction', 'in')->where('id', '<', $text->getKey())
            ->whereIn('type', ['image', 'document'])->where('created_at', '>=', $text->created_at->copy()->subSeconds(self::TOGETHER))
            ->orderByDesc('id')->first();

        return $proof !== null && self::flagged($proof) ? $proof : null;
    }

    /** This proof already got its reply (or another run is sending it now): the buyer hears it once. */
    public static function answered(WaConversation $conversation, WaMessage $proof, string $reply): bool
    {
        return WaMessage::query()->where('conversation_id', $conversation->getKey())->where('direction', 'out')
            ->where('id', '>', $proof->getKey())->where('body', $reply)->exists();
    }

    /** Takes the one reply of this proof; false when another run already took it. */
    public static function claim(WaMessage $proof): bool
    {
        return Cache::add('payment-proof-reply:'.$proof->getKey(), true, now()->addDay());
    }

    /** The reply: the shop's own text (Arahan AI) when it says nothing about a payment being received, else DEFAULT. */
    public static function text(?Tenant $tenant): string
    {
        return AiSettings::of($tenant)->proofMessage();
    }

    /** No "lunas", "diterima", "pembayaran sudah masuk", and no amount. "Bukti transfer sudah kami terima" is fine. */
    public static function safe(string $text): bool
    {
        $rest = (string) preg_replace('/\bbukti\s+(?:transfer|tf|bayar|pembayaran)\w*/iu', 'bukti', $text);

        return ! preg_match('/\d|\blunas\b|\bditerima\b/iu', $rest) && ! ShopTools::claimsPaymentReceived($rest);
    }
}
