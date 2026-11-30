<?php

namespace App\Ai;

use App\Automation\RetailStages;
use App\Leads\ChatShippingDetails;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\WaConversation;
use App\Models\WaMessage;
use Carbon\CarbonInterface;

/**
 * The shipping cost or total an admin already wrote by hand in the chat (Prompt AE, 30-11-2026, lead #1251): the AI
 * never says "ongkir sedang dicek" over it and never hands the chat over again for the shipping or the destination.
 *
 * It holds when a person (the Inbox, or WhatsApp on the phone) sent a message naming "ongkir" or "total" with an
 * amount, after the current order started, and the order is not recorded and has no parcel or shipping stage since.
 * An order starts when the lead is created, a draft order is written, the buyer sends a form's order message, or
 * the previous order was recorded or ended ("Selesai"/"Batal"). It ends when the order is recorded or closed, or the
 * buyer starts a new order. Nothing is stored: it is read from the chat and the lead's activities each time, and a
 * chat without such a message behaves exactly as before. Must run inside the tenant.
 */
final class AdminAmounts
{
    /** The one reply to a buyer who only agrees to the admin's details. */
    public const AGREED_REPLY = 'Baik kak, pesanannya kami proses ya 🙏';

    /** Told to the model while the admin's amounts hold. */
    public const NOTE = 'RINCIAN DARI ADMIN: admin sudah menghitung ongkir/total pesanan ini secara manual di chat (pesan admin: "%s"). '
        .'Angka admin itu yang berlaku: jangan menghitung atau mengecek ongkir lagi, jangan mengatakan ongkir sedang dicek, dan jangan menyebut ongkir atau total '
        .'yang berbeda dari angka admin. Bila pembeli hanya menyetujui, jawab singkat bahwa pesanannya diproses, atau panggil '.ReplySignals::SILENT_TOOL.' bila tidak perlu dijawab. '
        .'Pertanyaan lain dijawab seperti biasa. Bila pembeli meminta ongkir/total yang lain atau mengubah pesanan, panggil '.ReplySignals::HANDOFF_TOOL.'.';

    /** The second try after an answer that said the shipping is being checked. */
    public const CHECKING_NOTE = 'PERBAIKI: admin sudah menulis ongkir/total di chat, jadi jangan mengatakan ongkir sedang dicek. Tulis ulang balasannya memakai angka admin, atau panggil '
        .ReplySignals::HANDOFF_TOOL.' bila tidak bisa.';

    public const DIFFERENT_REASON = 'AI hampir menyebut ongkir atau total yang berbeda dari angka admin di chat';

    private const WORDS = '(?:ongkir|ongkos\s*kirim|biaya\s*(?:kirim|pengiriman)|total)';

    /** How far after "ongkir"/"total" an amount may stand on the same line ("Ongkir JNE REG: Rp44.000"). */
    private const REACH = 30;

    /** People's messages and buyer's messages looked at, newest first. */
    private const SCAN = 100;

    /**
     * The admin's message whose amounts hold for the buyer's message $text, or null.
     *
     * @return array{message: WaMessage, amounts: list<int>}|null
     */
    public static function current(?Lead $lead, WaConversation $conversation, string $text = ''): ?array
    {
        if ($lead === null || $lead->getKey() === null || ClosedOrder::closed($lead)) {
            return null;
        }

        $forms = app(ChatShippingDetails::class);

        // The buyer starts a new order with this very message.
        if ($text !== '' && $forms->fromForm($text)) {
            return null;
        }

        $admin = WaMessage::query()->where('conversation_id', $conversation->getKey())->where('direction', 'out')
            ->where(fn ($q) => $q->where('origin', 'agent')->orWhere('from_phone', true))
            ->orderByDesc('id')->limit(self::SCAN)->get()
            ->first(fn (WaMessage $m) => self::named((string) $m->body) !== []);

        $start = self::orderStart($lead, $conversation, $forms);

        if ($admin === null || $admin->created_at->lessThan($start)) {
            return null;
        }

        return ['message' => $admin, 'amounts' => self::amountsOf($conversation, $admin, $start)];
    }

    /** "iya sudah sesuai", "Iyah kak", "ok": a plain yes, read like the COD check's OK with "iyah"/"yoi" as "iya". */
    public static function agrees(string $text): bool
    {
        $text = (string) preg_replace(['/\biy+a+h+\b/iu', '/\biy+a+\b/iu', '/\byo+i+\b/iu'], 'iya', trim($text));

        return CodCheck::agrees($text);
    }

    /** The short "pesanannya kami proses" already went out after this admin message. */
    public static function agreedReplySent(WaConversation $conversation, WaMessage $admin): bool
    {
        return WaMessage::query()->where('conversation_id', $conversation->getKey())->where('direction', 'out')
            ->where('id', '>', $admin->getKey())->where('body', self::AGREED_REPLY)->exists();
    }

    public static function note(array $held): string
    {
        return sprintf(self::NOTE, mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $held['message']->body)), 0, 400));
    }

    /** The answer names a shipping cost or total the admin did not write. */
    public static function differs(string $answer, array $held): bool
    {
        $named = self::named($answer);

        return $named !== [] && array_diff($named, $held['amounts']) !== [];
    }

    /** The answer says the shipping is still being checked ("ongkirnya sedang kami cek dulu"). */
    public static function saysChecking(string $answer): bool
    {
        return (bool) preg_match('/\b(?:ongkir|ongkos\s*kirim|biaya\s*kirim)\w*\b[^.!?\n]{0,60}\b(?:sedang|lagi|masih|akan|kami)\s+(?:kami\s+)?(?:cek|hitung|dicek|dihitung|konfirmasi|dikonfirmasi)\b'
            .'|\b(?:sedang|lagi|masih)\s+(?:kami\s+)?(?:cek|dicek|hitung|dihitung)\b[^.!?\n]{0,30}\bongkir/iu', $answer);
    }

    /**
     * Amounts that stand right after "ongkir"/"total" in a text ("Ongkir JNE Rp44.000", "Total: Rp213.000").
     * "Diskon ongkir"/"free ongkir" is a discount, not the shipping.
     *
     * @return list<int>
     */
    public static function named(string $text): array
    {
        $text = (string) preg_replace('/\b(?:diskon|potongan|subsidi|free|gratis)\s+(?:ongkir|ongkos\s*kirim)\b/iu', 'diskon', $text);
        $out = [];

        if (! preg_match_all('/\b'.self::WORDS.'\w*\b/iu', $text, $hits, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        foreach ($hits[0] as [$word, $at]) {
            $after = explode("\n", substr($text, $at + strlen($word)))[0];

            if (preg_match('/(?<![\d.,])(\d+(?:[.,]\d+)*)\s*(ribu|rb|k|juta|jt)?(?![\p{L}\d])/iu', $after, $m, PREG_OFFSET_CAPTURE) && $m[0][1] <= self::REACH
                && ($value = ShopTools::amounts($m[0][0])[0] ?? null) !== null && $value >= 1000) {
                $out[] = (int) $value;
            }
        }

        return array_values(array_unique($out));
    }

    /** Every amount the people wrote in this order, from its start to the admin message (the admin may split them over lines or messages). */
    private static function amountsOf(WaConversation $conversation, WaMessage $admin, CarbonInterface $since): array
    {
        $bodies = WaMessage::query()->where('conversation_id', $conversation->getKey())->where('direction', 'out')
            ->where(fn ($q) => $q->where('origin', 'agent')->orWhere('from_phone', true))
            ->where('id', '<=', $admin->getKey())->where('created_at', '>=', $since)
            ->orderByDesc('id')->limit(20)->pluck('body');

        return $bodies->flatMap(fn ($b) => ShopTools::amounts((string) $b))->unique()->values()->all();
    }

    /**
     * When the lead's current order started: the lead was created, a draft order was written, the buyer sent a
     * form's order message, or the previous order was recorded or ended.
     */
    private static function orderStart(Lead $lead, WaConversation $conversation, ChatShippingDetails $forms): CarbonInterface
    {
        $times = [$lead->created_at];
        $activity = LeadActivity::query()->where('lead_id', $lead->getKey())->whereIn('type', ['order_draft', 'order_recorded'])->latest('id')->first();
        $times[] = $activity?->created_at;
        $lead->loadMissing('stage');

        if (in_array((new RetailStages)->keyOf($lead->stage), [RetailStages::DONE, RetailStages::CANCELLED], true)) {
            $times[] = $lead->stage_entered_at;
        }

        $times[] = WaMessage::query()->where('conversation_id', $conversation->getKey())->where('direction', 'in')->where('type', 'text')
            ->orderByDesc('id')->limit(self::SCAN)->get(['id', 'body', 'created_at'])
            ->first(fn (WaMessage $m) => $forms->fromForm((string) $m->body))?->created_at;

        return max(array_filter($times));
    }
}
