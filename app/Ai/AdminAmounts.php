<?php

namespace App\Ai;

use App\Automation\RetailStages;
use App\Leads\ChatShippingDetails;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Property;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Shipping\CourierChoice;
use App\Shipping\Shipments\AutoShipments;
use App\Shipping\Shipments\StatusNotices;
use App\Shipping\Shipping;
use App\Shipping\ShippingQuote;
use App\Shipping\ShippingSettings;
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
 *
 * Prompt AF (30-11-2026): when the buyer accepts the admin's details (a plain yes, or only the way of paying), the order
 * is recorded through the usual order action with the admin's total and shipping (order()), the way of paying is asked
 * once when unknown, a yes within the agent's pause is answered when it ends, and CS is told when the order cannot be
 * recorded or needs a resi by hand.
 */
final class AdminAmounts
{
    /** The one reply to a buyer who only agrees to the admin's details. */
    public const AGREED_REPLY = 'Baik kak, pesanannya kami proses ya 🙏';

    /** Told to the model while the admin's amounts hold. */
    public const NOTE = 'RINCIAN DARI ADMIN: admin sudah menghitung ongkir/total pesanan ini secara manual di chat (pesan admin: "%s"). '
        .'Angka admin itu yang berlaku: jangan menghitung atau mengecek ongkir lagi, jangan mengatakan ongkir sedang dicek, dan jangan menyebut ongkir atau total '
        .'yang berbeda dari angka admin. Jangan menulis bahwa pesanan dicatat, diproses, atau dikemas: bila pembeli menyetujui rincian admin, panggil '.ReplySignals::HANDOFF_TOOL.' agar CS mencatatnya. '
        .'Panggil '.ReplySignals::SILENT_TOOL.' bila tidak perlu dijawab. '
        .'Pertanyaan lain dijawab seperti biasa. Bila pembeli meminta ongkir/total yang lain atau mengubah pesanan, panggil '.ReplySignals::HANDOFF_TOOL.'.';

    /** The second try after an answer that said the shipping is being checked. */
    public const CHECKING_NOTE = 'PERBAIKI: admin sudah menulis ongkir/total di chat, jadi jangan mengatakan ongkir sedang dicek. Tulis ulang balasannya memakai angka admin, atau panggil '
        .ReplySignals::HANDOFF_TOOL.' bila tidak bisa.';

    /** Why CS takes an order the buyer accepted from the admin's details. */
    public const CONFLICT_REASON = 'Pembeli menyetujui rincian admin, tetapi pesanan tidak bisa dicatat otomatis';

    public const DIFFERENT_REASON = 'AI hampir menyebut ongkir atau total yang berbeda dari angka admin di chat';

    private const WORDS = '(?:ongkir|ongkos\s*kirim|biaya\s*(?:kirim|pengiriman)|total)';

    /** How far after "ongkir"/"total" an amount may stand on the same line ("Ongkir JNE REG: Rp44.000"). */
    private const REACH = 30;

    /** People's messages and buyer's messages looked at, newest first. */
    private const SCAN = 100;

    /**
     * The admin's message whose amounts hold for the buyer's message $text, or null.
     *
     * @return array{message: WaMessage, amounts: list<int>, start: CarbonInterface}|null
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

        return ['message' => $admin, 'amounts' => self::amountsOf($conversation, $admin, $start), 'start' => $start];
    }

    /**
     * "iya sudah sesuai", "Iyah kak", "ok", "yang lainnya sudah sesuai", "lainnya sudah benar", "betul": a plain yes,
     * read like the COD check's OK with "iyah"/"yoi" as "iya" and "(yang) lainnya/semuanya/datanya" as filler (Prompt
     * AO, lead #1283). A reply that also changes something ("dusun dihilangkan saja, yang lainnya sudah sesuai") is no yes.
     */
    public static function agrees(string $text): bool
    {
        $text = (string) preg_replace(['/\biy+a+h+\b/iu', '/\biy+a+\b/iu', '/\byo+i+\b/iu'], 'iya', trim($text));
        $text = (string) preg_replace('/\b(?:yang|yg|lain|lainnya|lainya|sisanya|semua|semuanya|smua|data|datanya|rincian|rinciannya|detail|detailnya|itu|sdh)\b/iu', ' ', $text);

        return trim((string) preg_replace('/[\p{P}\s]+/u', '', $text)) !== '' && CodCheck::agrees(trim($text));
    }

    /**
     * The buyer accepts the admin's details: a plain yes ("iya sudah sesuai"), or a reply that only picks the way of
     * paying ("COD", "iya cod kak", "transfer aja"). A question, a change or anything more is left to the model.
     */
    public static function accepts(string $text): bool
    {
        return self::agrees($text) || self::payment($text) !== null;
    }

    /** "cod", "iya COD kak", "transfer aja", "tf ya": the reply only picks the way of paying. */
    public static function payment(string $text): ?string
    {
        $text = (string) preg_replace(['/\biy+a+h+\b/iu', '/\byo+i+\b/iu'], 'iya', trim($text));

        if (CodCheck::choosesCod($text)) {
            return 'cod';
        }

        if ($text === '' || mb_strlen($text) > 60 || str_contains($text, '?') || ! CodCheck::choosesTransfer($text)) {
            return null;
        }

        $rest = trim((string) preg_replace(['/\b(?:transfer|tf|trf|bayar|pakai|pake|via|lewat|metode|pembayaran|bayarnya|aja|saja|ya)\b/iu'], ' ', $text));

        return trim((string) preg_replace('/[\p{P}\s]+/u', '', $rest)) === '' || ReplySignals::acknowledgement($rest) ? 'transfer' : null;
    }

    /**
     * What the order the buyer accepted holds (Prompt AF, 30-11-2026): the products, address and courier from the
     * chat and the lead, with what the admin wrote winning (a product line "Tas Badminton Hitam x1", "Warna:",
     * "Jumlah:", "Alamat:", "Nama:", a courier name), the admin's total and paid shipping (never priced again), and
     * the way of paying (the buyer's reply, else the admin's message, else the lead's).
     *
     * - ok: input (catat_pesanan, status konfirmasi) and admin (total, ongkir) to record;
     * - payment: everything but the way of paying is known; only that is asked;
     * - conflict: the admin's numbers or the order cannot be read for certain (reason); CS takes it.
     *
     * @param  array{message: WaMessage, amounts: list<int>, start: CarbonInterface}  $held
     * @return array{status: string, input?: array, admin?: array{total: int, ongkir: int}, reason?: string}
     */
    public static function order(Tenant $tenant, Lead $lead, WaMessage $inbound, array $held, string $text): array
    {
        $bodies = self::adminBodies($inbound->conversation_id, $held);
        $input = OrderConfirmation::chatOrder($tenant, $lead, $inbound, implode("\n", $bodies));
        $input = self::adminOrder($bodies, $input, $tenant);
        $items = Shipping::items((array) ($input['items'] ?? []));

        if ($items === []) {
            return ['status' => 'conflict', 'reason' => 'produk pesanan tidak bisa dibaca dari chat atau lead'];
        }

        if (blank($input['alamat'] ?? null)) {
            return ['status' => 'conflict', 'reason' => 'alamat kirim belum ada di lead atau pesan admin'];
        }

        $subtotal = (new ShippingQuote(ShippingQuote::OK, '', items: $items))->subtotal();
        $figures = self::figures($bodies, $subtotal);

        if (is_string($figures)) {
            return ['status' => 'conflict', 'reason' => $figures];
        }

        $payment = self::payment($text) ?? self::adminPayment($bodies)
            ?? (in_array($lead->payment_type, ShopTools::PAYMENTS, true) ? $lead->payment_type : null);
        $input = ['status' => 'konfirmasi'] + array_diff_key($input, ['status' => 1, 'pembayaran' => 1]) + array_filter(['pembayaran' => $payment]);

        return ['status' => $payment === null ? 'payment' : 'ok', 'input' => $input, 'admin' => $figures];
    }

    /** The question when the buyer accepted the admin's details but the way of paying is not known yet. */
    public const PAYMENT_QUESTION = 'Baik kak, terima kasih 🙏 Pembayarannya mau transfer atau COD (bayar di tempat)?';

    /** The way of paying was already asked after this admin message. */
    public static function paymentAsked(WaConversation $conversation, WaMessage $admin): bool
    {
        return WaMessage::query()->where('conversation_id', $conversation->getKey())->where('direction', 'out')
            ->where('id', '>', $admin->getKey())->where('body', self::PAYMENT_QUESTION)->exists();
    }

    /**
     * The total and the paid shipping from the admin's messages, newest message first: its total (two different
     * totals in it: not certain), its shipping less a shipping discount it names. Without a total, the catalogue
     * prices plus the admin's shipping; without a shipping cost, the total less the catalogue prices (0 when the total
     * is below them: shipping included).
     *
     * @param  list<string>  $bodies  newest first
     * @return array{total: int, ongkir: int}|string the figures, or why they are not certain
     */
    public static function figures(array $bodies, ?int $subtotal): array|string
    {
        $total = null;
        $ongkir = null;

        foreach ($bodies as $body) {
            $named = self::labelled($body);

            if ($total === null && $named['total'] !== []) {
                if (count(array_unique($named['total'])) > 1) {
                    return 'total di pesan admin tidak pasti ('.implode(' / ', array_map(fn ($v) => ShippingQuote::rupiah($v), array_unique($named['total']))).')';
                }

                $total = $named['total'][0];
            }

            if ($ongkir === null && $named['ongkir'] !== []) {
                $ongkir = count(array_unique($named['ongkir'])) === 1 ? max(0, $named['ongkir'][0] - array_sum($named['diskon'])) : false;
            }
        }

        $ongkir = $ongkir === false ? null : $ongkir;
        $total ??= $ongkir !== null && $subtotal !== null ? $subtotal + $ongkir : null;

        if ($total === null) {
            return 'total pesanan tidak tertulis jelas di pesan admin';
        }

        // Not written: what the total leaves over the catalogue prices, else included ("sudah termasuk ongkir").
        $ongkir ??= $subtotal !== null && $total >= $subtotal ? $total - $subtotal : 0;

        if ($ongkir > $total) {
            return 'ongkir dan total di pesan admin tidak cocok';
        }

        return ['total' => $total, 'ongkir' => $ongkir];
    }

    /**
     * The order the admin's details recorded, as the lead still holds it: the newest order_recorded written from them,
     * with the lead's total and shipping unchanged since. Resi otomatis collects that total on delivery.
     *
     * @return array{total: int, ongkir: int}|null
     */
    public static function recorded(Lead $lead): ?array
    {
        $last = LeadActivity::query()->where('lead_id', $lead->getKey())->where('type', 'order_recorded')->latest('id')->first();
        $meta = (array) ($last?->meta ?? []);

        if (($meta['rincian_admin'] ?? false) !== true || (int) $lead->deal_value !== (int) ($meta['total'] ?? -1) || (int) $lead->shipping_cost !== (int) ($meta['ongkir'] ?? -1)) {
            return null;
        }

        return ['total' => (int) $meta['total'], 'ongkir' => (int) $meta['ongkir']];
    }

    /** CS hears of an order recorded from the admin's details that still needs a person: no resi on the way, or not recorded at all. */
    public static function afterRecorded(Lead $lead, array $outcome, string $payment): void
    {
        $notices = app(StatusNotices::class);

        if (! in_array($outcome['status'] ?? null, ['tercatat', ClosedOrder::SAME], true)) {
            $why = (string) ($outcome['pesan'] ?? $outcome['status'] ?? 'tidak diketahui');
            $lead->activities()->create(['type' => 'ai_handoff', 'body' => 'AI menyerahkan chat ke agen: pembeli menyetujui rincian admin, tetapi pesanan tidak bisa dicatat otomatis ('.$why.')']);
            $notices->alertLead($lead, 'Pesanan perlu dicatat manual', 'Pembeli menyetujui rincian admin, tetapi pesanan tidak bisa dicatat otomatis: '.$why);

            return;
        }

        $lead->refresh();

        if (($outcome['status'] ?? null) !== 'tercatat' || $payment !== 'cod' || Shipment::latestFor($lead) !== null || $lead->auto_shipment_state === AutoShipments::SCHEDULED) {
            return;
        }

        $why = $lead->auto_shipment_state === AutoShipments::SKIPPED && filled($lead->auto_shipment_note) ? $lead->auto_shipment_note : 'Resi otomatis tidak berjalan untuk pesanan ini. Buat resi manual.';
        $notices->alertLead($lead, 'Pesanan perlu resi manual', 'Pesanan dari rincian admin sudah dicatat AI (closing). '.$why);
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

    /** The answer tells the buyer the order is recorded or being processed ("pesanannya kami proses"). */
    public static function claimsProcessed(string $answer): bool
    {
        return (bool) preg_match('/\b(?:kami\s+)?(?:proses|diproses|catat|dicatat|tercatat|kemas|dikemas)\b/iu', $answer)
            && (bool) preg_match('/\b(?:pesanan|order|orderan|paket)\w*\b|\bkami\s+(?:proses|catat|kemas)\b/iu', $answer);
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

    /** @return list<string> the people's messages of this order, newest first, up to the admin message that holds */
    private static function adminBodies(int $conversationId, array $held): array
    {
        return WaMessage::query()->where('conversation_id', $conversationId)->where('direction', 'out')
            ->where(fn ($q) => $q->where('origin', 'agent')->orWhere('from_phone', true))
            ->where('id', '<=', $held['message']->getKey())->where('created_at', '>=', $held['start'])
            ->orderByDesc('id')->limit(20)->pluck('body')->map(fn ($b) => (string) $b)->all();
    }

    /**
     * Amounts right after "total", "ongkir" and "diskon/potongan ongkir" in a text, line by line. An amount belongs
     * to the nearest word before it ("Ongkirnya Rp44.000 kak, total Rp213.000": 44.000 shipping, 213.000 total).
     *
     * @return array{total: list<int>, ongkir: list<int>, diskon: list<int>}
     */
    private static function labelled(string $text): array
    {
        $out = ['total' => [], 'ongkir' => [], 'diskon' => []];
        $label = '/\b(?:(diskon|potongan|subsidi|free|gratis)\s+)?('.self::WORDS.')\w*\b/iu';

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (! preg_match_all($label, $line, $hits, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($hits as $hit) {
                $after = substr($line, $hit[0][1] + strlen($hit[0][0]));
                $after = preg_split('/\b(?:diskon|potongan|subsidi|free|gratis|ongkir|ongkos|biaya|total|harga)\b/iu', $after)[0];

                if (! preg_match('/(?<![\d.,])(\d+(?:[.,]\d+)*)\s*(ribu|rb|k|juta|jt)?(?![\p{L}\d])/iu', $after, $m, PREG_OFFSET_CAPTURE) || $m[0][1] > self::REACH
                    || ($value = ShopTools::amounts($m[0][0])[0] ?? null) === null) {
                    continue;
                }

                $kind = ($hit[1][1] ?? -1) >= 0 && $hit[1][0] !== '' ? 'diskon' : (preg_match('/^total/iu', $hit[2][0]) ? 'total' : 'ongkir');
                $out[$kind][] = (int) $value;
            }
        }

        return $out;
    }

    /** "COD" or "transfer" in the admin's newest message that names one (not both). */
    private static function adminPayment(array $bodies): ?string
    {
        foreach ($bodies as $body) {
            $cod = preg_match('/\bCOD\b|bayar\s+di\s*tempat/iu', $body) === 1;
            $transfer = preg_match('/\btransfer\b|\bTF\b/iu', $body) === 1;

            if ($cod xor $transfer) {
                return $cod ? 'cod' : 'transfer';
            }
        }

        return null;
    }

    /**
     * The order as the admin wrote it, over what the chat and the lead hold: a catalogue product with its variant and
     * quantity ("Tas Badminton Hitam x1"), "Warna/Varian/Ukuran:", "Jumlah/Qty:", "Alamat:", "Nama:", and a courier
     * of the shop named in the newest message.
     *
     * @param  list<string>  $bodies  newest first
     */
    private static function adminOrder(array $bodies, array $input, Tenant $tenant): array
    {
        $products = Property::query()->get(['id', 'name'])->sortByDesc(fn (Property $p) => mb_strlen($p->name));

        foreach ($bodies as $body) {
            $items = [];

            foreach (preg_split('/\R/u', $body) ?: [] as $line) {
                foreach ($products as $product) {
                    if (mb_strlen($product->name) >= 3 && preg_match('/'.preg_quote($product->name, '/').'\s*(.*?)\s*(?:\bx\s*(\d{1,3})\b|\b(\d{1,3})\s*(?:pcs|buah|unit|item)\b)/iu', $line, $m)) {
                        $variant = trim((string) preg_replace('/^(?:warna|varian|ukuran|size)\s*:?\s*|[,:;\-]+$/iu', '', trim($m[1])));
                        $items[] = array_filter(['product_id' => $product->id, 'varian' => $variant !== '' ? $variant : null, 'jumlah' => (int) ($m[2] !== '' ? $m[2] : ($m[3] ?? 1))]);

                        continue 2;
                    }
                }
            }

            $field = fn (string $names) => preg_match('/^\s*(?:'.$names.')\s*:\s*(.+)$/imu', $body, $f) ? trim($f[1]) : null;

            if ($items === [] && count((array) ($input['items'] ?? [])) === 1) {
                $item = $input['items'][0];
                $variant = $field('warna|varian|ukuran|size');
                $quantity = $field('jumlah|qty');
                $items = $variant !== null || ($quantity !== null && (int) $quantity > 0)
                    ? [array_filter(['varian' => $variant ?? ($item['varian'] ?? null), 'jumlah' => $quantity !== null && (int) $quantity > 0 ? (int) $quantity : ($item['jumlah'] ?? 1)]) + $item] : [];
            }

            if ($items !== []) {
                $input['items'] = $items;
            }

            if (($address = $field('alamat(?:\s+kirim)?')) !== null && mb_strlen($address) >= 10) {
                $input['alamat'] = $address;
            }

            if (($name = $field('nama(?:\s+penerima)?')) !== null && mb_strlen($name) >= 2) {
                $input['nama'] = $name;
            }

            if ($items !== [] || $address !== null) {
                break;
            }
        }

        $brands = CourierChoice::brands($bodies[0] ?? '');

        if (count($brands) === 1) {
            $settings = ShippingSettings::of($tenant);
            $named = array_values(array_filter($settings->couriers(), fn ($c) => CourierChoice::brand($c) === $brands[0]));
            $primary = $settings->primaryCourier();
            $input['kurir'] = $primary !== null && in_array($primary, $named, true) ? $primary : ($named[0] ?? $input['kurir'] ?? null);
        }

        return array_filter($input, fn ($v) => filled($v));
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
