<?php

namespace App\Ai;

use App\Models\AiDraft;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\WaMessage;
use App\Payments\PaymentInstructions;
use App\Shipping\ShippingQuote;
use App\Shipping\ShippingSettings;

/**
 * A buyer's "ok" to the order summary the chat just sent. The order is built from that summary: the order the AI
 * drafted for it, else what the lead holds (form or landing page), with the way of paying and the courier from
 * the lead or the summary text. GenerateAiReply records it like the AI's own catat_pesanan (status konfirmasi),
 * so StageAutomation moves the lead once the reply is really sent. Must run inside the tenant.
 */
class OrderConfirmation
{
    /** A message that summarises an order: money and words like total, ringkasan, rincian, konfirmasi. */
    private const SUMMARY = '/\b(?:total|ringkasan|rincian|konfirmasi|pesanan(?:nya)?|order(?:an)?)\b/iu';

    /** Told to the model when the draft order of a form message is already written. */
    public const DRAFT_NOTE = 'PESANAN DRAFT SUDAH DICATAT oleh sistem dari formulir pembeli (pesan terakhir adalah pesan pembuka dari formulir). Jangan memanggil '
        .ShopTools::RECORD.' lagi dan jangan menyerahkan ke admin karena pesan ini. Rangkum pesanannya singkat (produk, varian, jumlah, alamat, ongkir dan total dari hasil cek ongkir), '
        .'lalu minta pembeli membalas OK/SESUAI bila sudah benar dan memilih cara bayar: transfer atau COD.';

    /** Told to the model when the form's order cannot be drafted yet because one part of the address is missing. */
    public const FORM_GAP_NOTE = 'PESANAN DARI FORMULIR BELUM DICATAT karena satu bagian alamat kurang (pesan terakhir adalah pesan pembuka dari formulir): %s '
        .'Dalam satu pesan: rangkum pesanannya singkat (produk, varian, jumlah, alamat, ongkir dan total dari hasil cek ongkir), tanyakan bagian alamat itu saja, '
        .'dan minta pembeli memilih cara bayar: transfer atau COD. Jangan menyerahkan ke admin karena pesan ini.';

    /** How long a summary waits for its "ok". */
    private const WITHIN_HOURS = 72;

    /**
     * @param  array<string, mixed>  $input  catat_pesanan input, status konfirmasi
     * @param  list<string>  $missing  what the buyer still has to choose, in words
     * @param  bool  $checkFirst  a COD order of a shop with the COD check on that has no OK to its check yet: the
     *                            system's check (App\Ai\CodCheck) goes out instead, nothing is recorded
     * @param  bool  $checked  the buyer's OK to the system's COD check: the order may be recorded
     */
    public function __construct(public readonly array $input, public readonly array $missing, public readonly bool $checkFirst = false, public readonly bool $checked = false) {}

    /**
     * The order a "yes" agrees to. With "Konfirmasi ulang sebelum closing COD" on, a COD order is recordable only when
     * this yes answers the system's check (CodCheck::verdict approved); any other yes (to the first summary, to an
     * answer) is checkFirst. A transfer order is unchanged.
     */
    public static function pending(Tenant $tenant, Lead $lead, WaMessage $inbound): ?self
    {
        if (CodCheck::applies($tenant) && ($check = CodCheck::pending($lead)) !== null
            && CodCheck::verdict($lead, $inbound, trim((string) $inbound->body)) === 'approved') {
            return new self(CodCheck::order($check), [], checked: true);
        }

        $order = self::summaryOrder($tenant, $lead, $inbound);

        if ($order === null) {
            return null;
        }

        [$input, $missing] = $order;

        return new self($input, $missing, CodCheck::applies($tenant) && ($input['pembayaran'] ?? null) === 'cod');
    }

    /**
     * The order the summary the chat just sent shows, and what it still lacks: null when the last message sent is no
     * order summary (or a payment instruction), is older than three days, or an order was recorded since.
     *
     * @return array{0: array, 1: list<string>}|null
     */
    public static function summaryOrder(Tenant $tenant, Lead $lead, WaMessage $inbound): ?array
    {
        $summary = WaMessage::query()->where('conversation_id', $inbound->conversation_id)->where('direction', 'out')
            ->where('id', '<', $inbound->getKey())->latest('id')->first();

        // The system's payment instruction (App\Payments\PaymentInstructions) follows a recorded order: an "ok" to it records nothing.
        if ($summary === null || $summary->origin === PaymentInstructions::ORIGIN
            || $summary->created_at?->lt(now()->subHours(self::WITHIN_HOURS)) || ! self::summarises((string) $summary->body)) {
            return null;
        }

        // Already recorded after that summary: a second "ok" records nothing.
        if (LeadActivity::query()->where('lead_id', $lead->getKey())->where('type', 'order_recorded')
            ->where('created_at', '>=', $summary->created_at)->exists()) {
            return null;
        }

        // An order already closed (a parcel, the shipping stage): an "ok" records nothing, not even to a check or summary sent
        // after it. Only a new order the buyer started since (a draft written after it closed) can be agreed to.
        if (ClosedOrder::closed($lead) && ! ClosedOrder::newOrderStarted($lead)) {
            return null;
        }

        $input = self::orderInput($tenant, $lead, (string) $summary->body, self::draftedOrder($inbound));

        $missing = array_keys(array_filter([
            'produk' => blank($input['items'] ?? null),
            'alamat kirim' => blank($input['alamat'] ?? null) || blank($input['kota'] ?? null),
            'kurir' => blank($input['kurir'] ?? null),
            'cara bayar' => blank($input['pembayaran'] ?? null),
        ]));

        return [$input + ['status' => 'konfirmasi'], $missing];
    }

    /**
     * The draft order of the message a form opens the chat with, written from what the form saved (never left to
     * the model), and the summary sent when the model cannot write one, with the note for the model. When the address
     * lacks only its RT/RW (or a house number or landmark) nothing is drafted, and the summary asks that part with the
     * way of paying. Null when the form left something else out or the shipping cannot be priced: the model (or a
     * person) asks as usual.
     *
     * @return array{0: ?array{name: string, input: array, result: array}, 1: string, 2: LeadQuote, 3: string}|null
     */
    public static function fromForm(Tenant $tenant, Lead $lead, ShopTools $shop, ?ProductContext $products = null): ?array
    {
        $quote = LeadQuote::forLead($tenant, $lead, $products);
        $option = $quote?->quote->options[0] ?? null;
        $subtotal = $quote?->quote->subtotal();

        if ($quote === null || ! $quote->quote->ok() || $option === null || $subtotal === null) {
            return null;
        }

        // A new order form from a buyer whose earlier order is closed is a new order.
        $input = array_diff_key(self::orderInput($tenant, $lead, '', null), ['pembayaran' => 1, 'kurir' => 1]) + ['status' => 'draft']
            + (ClosedOrder::closed($lead) ? ['pesanan_baru' => true] : []);
        $result = $shop->run(ShopTools::RECORD, $input);
        $shop->forget();
        // The address lacks one part (its RT/RW, or a house number or landmark): nothing is drafted, and the first
        // message asks that part only, with the way of paying.
        $gap = ($result['status'] ?? null) === 'data_belum_lengkap' ? (self::problem($result) ?? []) : [];

        if (($result['status'] ?? null) !== 'draft_tercatat' && ($gap === [] || array_diff($gap, self::ADDRESS_PARTS) !== [])) {
            return null;
        }

        $names = Property::query()->whereIn('id', array_column($input['items'], 'product_id'))->pluck('name', 'id');
        $lines = array_map(fn (array $i) => '- '.trim(($names[$i['product_id'] ?? 0] ?? $i['produk'] ?? 'Produk').' '.($i['varian'] ?? '')).' x '.(int) ($i['jumlah'] ?? 1), $input['items']);
        $fallback = implode("\n", array_filter([
            'Halo kak '.$input['nama'].', terima kasih 🙏 '.($gap === [] ? 'Pesanan sudah kami catat sebagai draft:' : 'Rincian pesanannya:'),
            ...$lines,
            'Dikirim ke: '.$input['alamat'],
            'Ongkir '.$option->courier.': '.ShippingQuote::rupiah($option->price),
            'Total: '.ShippingQuote::rupiah($subtotal + $option->price),
            $gap === [] ? 'Mohon balas OK/SESUAI bila sudah benar, dan pilih cara bayar: transfer atau COD ya kak.'
                : self::askPart($gap).' Lalu bayarnya mau transfer atau COD (bayar di tempat) ya kak?',
        ]));

        if ($gap !== []) {
            return [null, $fallback, $quote, sprintf(self::FORM_GAP_NOTE, (string) $result['pesan'])];
        }

        return [['name' => ShopTools::RECORD, 'input' => $input, 'result' => $result], $fallback, $quote, self::DRAFT_NOTE];
    }

    /** The parts of an address the buyer may be asked for alone (App\Ai\ShopTools::addressGap). */
    public const ADDRESS_PARTS = ['RT/RW', 'nomor rumah atau patokan'];

    /** The question for the one missing part of an address. */
    public static function askPart(array $missing): string
    {
        return in_array('RT/RW', $missing, true) ? 'RT/RW-nya berapa kak? Kalau tidak ada RT/RW, boleh nomor rumah atau patokannya.'
            : 'Nomor rumah atau patokan rumahnya apa kak?';
    }

    /**
     * The order the chat holds for a confirmation that is not a reply to a summary (App\Ai\AdminAmounts): the order
     * the AI drafted in this chat, else what the lead holds, with the courier and way of paying read from $text.
     */
    public static function chatOrder(Tenant $tenant, Lead $lead, WaMessage $inbound, string $text): array
    {
        return self::orderInput($tenant, $lead, $text, self::draftedOrder($inbound));
    }

    /** catat_pesanan input from the order the AI drafted, else what the lead holds, and the summary text. */
    private static function orderInput(Tenant $tenant, Lead $lead, string $text, ?array $draft): array
    {
        $destination = LeadQuote::destination($lead);

        return array_filter([
            'items' => $draft['items'] ?? LeadQuote::items($lead),
            'nama' => $draft['nama'] ?? $lead->name,
            'alamat' => $draft['alamat'] ?? $lead->shipping_address,
            'kota' => $draft['kota'] ?? $destination['kota'] ?? null,
            'provinsi' => $draft['provinsi'] ?? $destination['provinsi'] ?? null,
            'kecamatan' => $draft['kecamatan'] ?? $destination['kecamatan'] ?? null,
            'kurir' => $draft['kurir'] ?? self::courier($tenant, $lead, $text),
            'pembayaran' => $draft['pembayaran'] ?? self::payment($lead, $text),
            'pesanan_baru' => ($draft['pesanan_baru'] ?? false) === true ? true : null,
        ], fn ($v) => filled($v));
    }

    public static function summarises(string $text): bool
    {
        return ShopTools::amounts($text) !== [] && preg_match(self::SUMMARY, $text) === 1;
    }

    /** What the model is told before it writes the reply. */
    public static function recordedNote(array $result, string $payment, bool $systemSends = false): string
    {
        // Rekening di Pengaturan > Pembayaran: sistem yang mengirim instruksi bayar, bukan AI.
        if ($payment !== 'cod' && $systemSends) {
            return implode("\n", [
                'PESANAN SUDAH DICATAT oleh sistem karena pembeli menyetujui ringkasan pesanan. Hasil '.ShopTools::RECORD.':',
                json_encode($result, JSON_UNESCAPED_UNICODE),
                'Balas konfirmasi singkat, satu atau dua kalimat, dengan total dari hasil ini. '.ShopTools::SYSTEM_SENDS_NOTE
                .' Jangan memanggil '.ShopTools::RECORD.' lagi, jangan melampirkan foto, dan jangan menyerahkan ke admin.',
            ]);
        }

        return implode("\n", [
            'PESANAN SUDAH DICATAT oleh sistem karena pembeli menyetujui ringkasan pesanan. Hasil '.ShopTools::RECORD.':',
            json_encode($result, JSON_UNESCAPED_UNICODE),
            'Balas konfirmasi singkat, satu atau dua kalimat, dengan total dari hasil ini. '.($payment === 'cod'
                ? 'Bayar di tempat (COD): sampaikan total dibayar saat paket diterima dan pesanan segera dikemas.'
                : 'Transfer: minta pembeli mentransfer sebesar total (rekening sesuai PENGETAHUAN). Jangan menyatakan pembayaran sudah diterima.')
            .' Jangan memanggil '.ShopTools::RECORD.' lagi, jangan melampirkan foto, dan jangan menyerahkan ke admin.',
        ]);
    }

    /** The note when the buyer said yes but something must still be chosen. */
    public static function missingNote(array $missing): string
    {
        return 'Pembeli menyetujui ringkasan pesanan, tetapi '.implode(' dan ', $missing).' belum diketahui. Tanyakan itu dalam satu pesan singkat'
            .(in_array('cara bayar', $missing, true) ? ' (cara bayar: transfer atau COD)' : '')
            .(array_intersect($missing, self::ADDRESS_PARTS) !== [] ? '. Tanyakan hanya bagian alamat itu; bagian alamat lain sudah ada, jangan meminta ulang seluruh alamat' : '')
            .'. Jangan mencatat pesanan dulu dan jangan menyerahkan ke admin.';
    }

    /** What is sent when the model cannot write the reply: the order is never left unanswered. */
    public static function fallback(?array $result, string $payment, array $missing, Tenant $tenant): string
    {
        if ($result !== null) {
            return 'Siap kak, pesanannya sudah kami catat. '.(isset($result['total_teks']) ? 'Totalnya '.$result['total_teks'].($payment === 'cod' ? ' dibayar saat paket diterima (COD)' : '').'. ' : '')
                .($payment === 'cod' ? 'Pesanan segera kami kemas ya kak 🙏' : (PaymentInstructions::applies($tenant)
                    ? 'Rekening dan nominal transfernya kami kirim di pesan berikut ya kak 🙏' : 'Silakan transfer sesuai total, nanti admin kami cek dulu ya kak 🙏'));
        }

        $couriers = ShippingSettings::of($tenant)->couriers();

        return 'Siap kak. '.implode(' ', array_filter([
            in_array('kurir', $missing, true) ? 'Mau pakai kurir apa'.($couriers !== [] ? ' ('.implode(' atau ', $couriers).')' : '').'?' : null,
            in_array('cara bayar', $missing, true) ? 'Bayarnya mau transfer atau COD (bayar di tempat)?' : null,
            in_array('alamat kirim', $missing, true) ? 'Boleh dikirim alamat lengkapnya (jalan, nomor rumah, RT/RW, kelurahan, kecamatan, kota)?' : null,
            array_intersect($missing, self::ADDRESS_PARTS) !== [] ? self::askPart($missing) : null,
            in_array('produk', $missing, true) ? 'Produk dan jumlahnya yang mana ya kak?' : null,
        ]));
    }

    /** What the buyer still has to give when recording failed, in words; null when a person must take over. */
    public static function problem(array $result): ?array
    {
        // Only the RT/RW, or the house number or landmark, is missing: that part is asked, never the whole address.
        $part = match ($result['bagian'] ?? null) {
            'rt_rw' => ['RT/RW'],
            'landmark' => ['nomor rumah atau patokan'],
            default => null,
        };

        return match ($result['status'] ?? null) {
            'kurir_belum_dipilih' => ['kurir'],
            'alamat_belum_lengkap' => $part ?? ['alamat kirim'],
            'data_belum_lengkap' => $part,
            'tujuan_belum_jelas' => ['alamat kirim'],
            default => null,
        };
    }

    /** The order the AI drafted in this chat (catat_pesanan status draft), most recent first. */
    private static function draftedOrder(WaMessage $inbound): ?array
    {
        $drafts = AiDraft::query()->where('conversation_id', $inbound->conversation_id)->where('message_id', '<', $inbound->getKey())
            ->whereNotNull('actions')->latest('id')->limit(5)->get();

        foreach ($drafts as $draft) {
            foreach (array_reverse((array) $draft->actions) as $action) {
                if (($action['type'] ?? null) === 'order' && is_array($action['input'] ?? null)) {
                    return array_diff_key($action['input'], ['status' => 1]);
                }
            }
        }

        return null;
    }

    private static function payment(Lead $lead, string $summary): ?string
    {
        if (in_array($lead->payment_type, ShopTools::PAYMENTS, true)) {
            return $lead->payment_type;
        }

        $cod = preg_match('/\bCOD\b|bayar\s+di\s+tempat/iu', $summary) === 1;
        $transfer = preg_match('/\btransfer\b|\bTF\b/iu', $summary) === 1;

        return ($cod xor $transfer) ? ($cod ? 'cod' : 'transfer') : null;
    }

    private static function courier(Tenant $tenant, Lead $lead, string $summary): ?string
    {
        if (filled($lead->courier)) {
            return $lead->courier;
        }

        $couriers = ShippingSettings::of($tenant)->couriers();
        $named = array_values(array_filter($couriers, fn ($c) => mb_stripos($summary, $c) !== false));

        // Not named: the shop's primary courier, the only one quoted unless the buyer asked for another.
        return count($named) === 1 ? $named[0] : ShippingSettings::of($tenant)->primaryCourier();
    }
}
