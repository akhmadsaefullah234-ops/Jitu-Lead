<?php

namespace App\Ai;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Tenant;
use App\Models\WaMessage;
use App\Shipping\Shipping;
use App\Shipping\ShippingItem;
use App\Shipping\ShippingQuote;

/**
 * "Konfirmasi ulang sebelum closing COD" (Pengaturan & Alat > Mode AI, shops only, off unless an admin turns it on).
 * A COD order the AI closes takes two replies from the buyer: choosing COD gets the system's order check (built here
 * from the order and a fresh shipping check, never the model's own words), and only an OK/SESUAI to that check,
 * written after it, records the order. Transfer orders are not touched.
 *
 * The state is explicit on the lead: every check sent is an activity order_check_sent (meta: the message it went
 * out in and the order it shows). A check waits until an order is recorded after it or it is cancelled
 * (order_check_cancelled, when the buyer moves to transfer). Must run inside the tenant.
 */
final class CodCheck
{
    public const SENT = 'order_check_sent';

    public const CANCELLED = 'order_check_cancelled';

    /** The AiDraft action that writes SENT once the check really went out (GenerateAiReply::applyActions). */
    public const ACTION = 'order_check';

    /** The last sentence of every check, word for word as the owner asked (29-11-2026). */
    public const CLOSING = 'Mohon diperiksa kembali pesanannya. Jika sudah sesuai, balas *OK* atau *SESUAI*. Setelah itu kami langsung lanjut proses pengirimannya.';

    /** Added to an answer (a question in the middle) and to the "Order masuk" follow-up while a check waits. */
    public const REMINDER = 'Bila pesanan COD-nya sudah sesuai, balas *OK* atau *SESUAI* ya kak, supaya langsung kami proses pengirimannya 🙏';

    /** How long a check waits for its OK (the "Order masuk" follow-ups run for days). */
    public const WAITS_DAYS = 7;

    /** Automatic replies a check and its closing reply may send on top of GenerateAiReply::MAX_AUTO_PER_HOUR. */
    public const EXTRA_PER_HOUR = 3;

    /** Told to the model of a shop that uses the check (part of the shop prompt). */
    public const RULE = 'KONFIRMASI COD: pesanan COD TIDAK langsung dicatat. Bila pembeli memilih COD, panggil '.ShopTools::RECORD.' dengan status konfirmasi dan pembayaran cod: '
        .'sistem lalu mengirim sendiri pesan konfirmasi pesanan, dan pesanan baru dicatat setelah pembeli membalas OK/SESUAI atas pesan itu. Jangan merangkum pesanan COD sendiri dan jangan '
        .'menyatakan pesanan COD sudah dicatat, diproses, atau dikemas. Bila pembeli mengubah produk, varian, jumlah, alamat, atau kurir, panggil '.ShopTools::RECORD.' status konfirmasi pembayaran cod lagi dengan data baru. '
        .'Pembayaran transfer berjalan seperti biasa.';

    /** Told to the model while a check waits for its OK. */
    public const WAITING_NOTE = 'PESAN KONFIRMASI PESANAN COD sudah dikirim sistem dan menunggu balasan OK/SESUAI pembeli; pesanan BELUM dicatat. Jawab pesan terakhir pembeli dengan singkat. '
        .'Jangan menyatakan pesanan sudah dicatat atau diproses; sistem menambahkan pengingat OK/SESUAI sendiri. Bila pembeli mengubah produk, varian, jumlah, alamat, atau kurir, panggil '
        .ShopTools::RECORD.' status konfirmasi pembayaran cod dengan data baru. Bila pembeli pindah ke transfer, panggil '.ShopTools::RECORD.' status konfirmasi pembayaran transfer.';

    /** What catat_pesanan answers the model instead of recording a COD order. */
    public const HELD_RESULT = 'Pesanan COD BELUM dicatat. Sistem mengirim pesan konfirmasi pesanan (rincian, alamat, total, COD) ke pembeli tepat setelah balasanmu dan menunggu OK/SESUAI. '
        .'Jangan merangkum pesanan dan jangan menyatakan pesanan dicatat. Bila pembeli juga bertanya sesuatu, jawab singkat pertanyaannya saja; bila tidak, jangan menulis apa pun.';

    /** Words that may sit next to "COD" in a reply that only picks it ("COD ok", "sesuai, COD", "cod aja kak"). */
    private const COD_WORDS = '/\bcod\b|\bbayar\s+(?:di\s+)?tempat\b|\bbayar\s+ditempat\b/iu';

    private const TRANSFER_WORDS = '/\btransfer\b|\btf\b|\btrf\b/iu';

    public static function applies(?Tenant $tenant): bool
    {
        return $tenant !== null && $tenant->industry()->key === 'retail' && AiSettings::of($tenant)->codCheck();
    }

    /** The check still waiting for its OK, or null. */
    public static function pending(?Lead $lead): ?LeadActivity
    {
        if ($lead === null) {
            return null;
        }

        $check = LeadActivity::query()->where('lead_id', $lead->getKey())->where('type', self::SENT)->latest('id')->first();

        if ($check === null || $check->created_at?->lt(now()->subDays(self::WAITS_DAYS))) {
            return null;
        }

        $after = LeadActivity::query()->where('lead_id', $lead->getKey())->whereIn('type', ['order_recorded', self::CANCELLED])->where('id', '>', $check->getKey())->exists();

        if ($after) {
            return null;
        }

        // The order closed another way after the check went out (a parcel booked or linked, CS moved the lead to
        // shipping): the check no longer counts, and nothing it shows is recorded (App\Ai\ClosedOrder).
        if (($closedAt = ClosedOrder::closedAt($lead)) !== null && $closedAt->gte($check->created_at)) {
            self::cancel($lead, 'pesanan sudah closing ('.ClosedOrder::reason($lead).')');

            return null;
        }

        return $check;
    }

    /**
     * What this buyer message means for the waiting check:
     * - approved: an OK/SESUAI written after the check, and the check is the last thing the chat sent;
     * - resend: an OK, but something else was sent after the check (an answer to a question), so it may agree to
     *   that instead: the check goes out again, short;
     * - model: an OK after other words of the buyer the AI has not answered (an address change): the model reads them;
     * - none: no check waits, or the message is not an OK.
     *
     * @return 'approved'|'resend'|'model'|'none'
     */
    public static function verdict(?Lead $lead, WaMessage $inbound, string $text): string
    {
        $check = self::pending($lead);

        if ($check === null || ! self::agrees($text)) {
            return 'none';
        }

        $sentId = (int) ($check->meta['message_id'] ?? 0);

        if ($sentId === 0 || $sentId >= $inbound->getKey()) {
            return 'resend';
        }

        $lastOut = (int) WaMessage::query()->where('conversation_id', $inbound->conversation_id)->where('direction', 'out')
            ->where('id', '<', $inbound->getKey())->max('id');

        // What the buyer wrote since the chat last answered, before this OK.
        $unanswered = WaMessage::query()->where('conversation_id', $inbound->conversation_id)->where('direction', 'in')
            ->where('id', '>', max($sentId, $lastOut))->where('id', '<', $inbound->getKey())->pluck('body');

        if ($unanswered->contains(fn ($body) => ! ReplySignals::acknowledgement((string) $body))) {
            return 'model';
        }

        return $lastOut === $sentId ? 'approved' : 'resend';
    }

    /** Words of a waiting COD check's OK on top of ReplySignals' yes words ("kirim aja", "silahkan di proses"). */
    public const AGREE_EXTRA = ['kirim', 'dikirim', 'kirimkan', 'proses', 'diproses', 'lanjutkan', 'ditunggu', 'aman'];

    /** Words that may sit around them: greetings, "COD", and the usual fillers ("paketnya", "segera", "mohon"). */
    public const FILLERS = ['cod', 'bayar', 'tempat', 'di', 'paket', 'paketnya', 'pesanan', 'pesanannya', 'segera', 'langsung', 'silakan', 'silahkan',
        'mohon', 'tolong', 'sdh', 'sudah', 'udah', 'kakak', 'agan', 'om', 'bos', 'bro', 'sist'];

    /**
     * Words that make the whole reply no OK: a no or a delay, a question, a day or time, a change, or another request
     * ("kirim foto", "kirim rekening"). Some of them are acknowledgement words elsewhere ("nanti", "sebentar").
     */
    public const BLOCKERS = ['jangan', 'ga', 'gak', 'gk', 'nggak', 'ngga', 'enggak', 'engga', 'tidak', 'tdk', 'belum', 'blm', 'nanti', 'ntar', 'tunggu', 'dulu',
        'sebentar', 'bentar', 'batal', 'cancel', 'pending', 'tahan', 'kapan', 'berapa', 'brp', 'gimana', 'bagaimana', 'apakah', 'apa', 'bisakah', 'kah',
        'tanggal', 'tgl', 'besok', 'lusa', 'senin', 'selasa', 'rabu', 'kamis', 'jumat', 'sabtu', 'minggu', 'jam', 'gajian', 'tapi', 'tp', 'ganti', 'ubah',
        'salah', 'warna', 'alamat', 'jumlah', 'tambah', 'kurang', 'foto', 'gambar', 'video', 'rekening', 'resi', 'bukti'];

    /** Words, at most, of an OK to a waiting check ("ok siap kak sudah sesuai, silahkan di proses ya min"). */
    public const MAX_AGREE_WORDS = 12;

    /**
     * The buyer's OK to a waiting COD check, used only by verdict(): ReplySignals::confirmation, or any mix, in any
     * order, of its yes words, AGREE_EXTRA, greetings, FILLERS, emoji and punctuation, with at least one yes word and
     * at most MAX_AGREE_WORDS words. A question mark, a number, a BLOCKERS word or any word not on these lists makes it
     * no OK: the model reads it and the check keeps waiting. ReplySignals itself, for every other flow, is unchanged.
     */
    public static function agrees(string $text): bool
    {
        if (ReplySignals::confirmation($text)) {
            return true;
        }

        $text = mb_strtolower(trim($text));

        if ($text === '' || str_contains($text, '?') || preg_match('/\d/u', $text)) {
            return false;
        }

        // "di tunggu", "di kirim", "di proses" as one word, so "tunggu" alone (or "tunggu dulu") still blocks.
        $text = (string) preg_replace('/\bdi\s+(tunggu|kirim|proses)/u', 'di$1', $text);
        $squeeze = fn (string $w) => (string) preg_replace('/(\p{L})\1+$/u', '$1', $w);
        $words = array_map($squeeze, preg_split('/[^\p{L}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        if ($words === [] || count($words) > self::MAX_AGREE_WORDS || array_intersect($words, self::BLOCKERS) !== []) {
            return false;
        }

        $agree = array_map($squeeze, [...ReplySignals::AGREE_WORDS, ...self::AGREE_EXTRA]);
        $known = array_map($squeeze, [...ReplySignals::ACK_WORDS, ...$agree, ...self::FILLERS]);

        return array_diff($words, $known) === [] && array_intersect($words, $agree) !== [];
    }

    /** The order the waiting check shows (catat_pesanan input, status konfirmasi, COD). */
    public static function order(LeadActivity $check): array
    {
        return ['status' => 'konfirmasi', 'pembayaran' => 'cod'] + (array) ($check->meta['input'] ?? []);
    }

    /**
     * A reply that only picks COD: "Cod", "COD ok", "sesuai, COD", "cod aja kak", "bayar di tempat". Anything more (a
     * question, a new address or colour) is left to the model, which asks for the check through catat_pesanan.
     */
    public static function choosesCod(string $text): bool
    {
        $text = trim($text);

        if ($text === '' || mb_strlen($text) > 60 || str_contains($text, '?') || ! preg_match(self::COD_WORDS, $text) || preg_match(self::TRANSFER_WORDS, $text)) {
            return false;
        }

        $rest = trim((string) preg_replace(['/\bcod\b/iu', '/\bbayar\b/iu', '/\bdi\s*tempat\b/iu', '/\b(?:pakai|pake|via|lewat|metode|pembayaran|bayarnya)\b/iu'], ' ', $text));

        return trim((string) preg_replace('/[\p{P}\s]+/u', '', $rest)) === '' || ReplySignals::acknowledgement($rest);
    }

    /** The buyer moves to transfer ("transfer aja", "tf ya kak") and does not name COD as well. */
    public static function choosesTransfer(string $text): bool
    {
        return preg_match(self::TRANSFER_WORDS, $text) === 1 && preg_match(self::COD_WORDS, $text) !== 1;
    }

    /** The waiting check is dropped: the transfer flow goes on as it always did. */
    public static function cancel(Lead $lead, string $why): void
    {
        $lead->activities()->create(['type' => self::CANCELLED, 'body' => 'Pesan konfirmasi COD dibatalkan: '.$why]);
    }

    /**
     * The check for an order, priced again like catat_pesanan. ok: the text and the order; otherwise the shipping
     * result (a "konfirmasi admin" zone goes to a person) or what is still missing, in catat_pesanan's words.
     *
     * @return array{status: string, text?: string, short?: string, input?: array, total?: int, result?: array}
     */
    public static function compose(Tenant $tenant, Lead $lead, array $input): array
    {
        $input = ['status' => 'konfirmasi', 'pembayaran' => 'cod'] + array_diff_key($input, ['status' => 1, 'pembayaran' => 1]);
        $courier = filled($input['kurir'] ?? null) ? trim((string) $input['kurir']) : null;
        $place = LeadQuote::exactPlace($lead, $input['kota'] ?? null);
        $quote = Shipping::quote($tenant, $input['kota'] ?? null, $input['provinsi'] ?? null, (array) ($input['items'] ?? []), $input['kecamatan'] ?? null,
            $courier, $input['kode_pos'] ?? $place['kode_pos'] ?? null, $input['kelurahan'] ?? $place['kelurahan'] ?? null, $lead);

        if (! $quote->ok()) {
            return ['status' => $quote->status, 'result' => $quote->toArray()];
        }

        $option = $courier === null ? ($quote->options[0] ?? null) : $quote->option($courier);

        if ($option === null) {
            return ['status' => 'kurir_belum_dipilih', 'result' => ['status' => 'kurir_belum_dipilih', 'pesan' => 'Tanyakan kurir: '.implode(', ', array_map(fn ($o) => $o->courier, $quote->options)).'.']];
        }

        $address = trim((string) ($input['alamat'] ?? ''));

        // The address is judged like the lead list's (its form parts, App\Leads\AddressCheck); a missing RT/RW is asked alone.
        $gap = $address === '' ? null : ShopTools::addressGap($address, ShopTools::addressParts($lead, $address));

        if ($address === '' || $gap !== null) {
            return ['status' => 'alamat_belum_lengkap', 'result' => array_filter(['status' => 'alamat_belum_lengkap',
                'pesan' => $address === '' ? 'Tanyakan alamat kirim lengkap.' : ShopTools::addressProblem($address, ShopTools::addressParts($lead, $address)), 'bagian' => $gap])];
        }

        $subtotal = $quote->subtotal();

        if ($subtotal === null) {
            return ['status' => 'harga_belum_ada', 'result' => ['status' => 'harga_belum_ada', 'pesan' => 'Harga produk belum diisi di katalog.']];
        }

        $total = $subtotal + $option->price;
        $name = filled($input['nama'] ?? null) ? trim((string) $input['nama']) : (string) $lead->name;
        $full = self::fullAddress($address, $lead, $input, $quote);
        $items = array_map(fn (ShippingItem $i) => trim($i->name.(filled($i->variant) ? ' ('.trim((string) $i->variant).')' : '')).' x '.$i->quantity, $quote->items);
        $phone = self::phone($lead->phone);

        $text = implode("\n", array_filter([
            '*Konfirmasi pesanan*',
            ...$items,
            filled($name) ? 'Penerima: '.$name : null,
            $phone !== null ? 'No. HP: '.$phone : null,
            'Alamat: '.$full,
            'Harga: '.ShippingQuote::rupiah($subtotal),
            'Ongkir '.$option->courier.': '.ShippingQuote::rupiah($option->discount() > 0 ? (int) $option->normalPrice : $option->price),
            $option->discount() > 0 ? 'Diskon ongkir: -'.ShippingQuote::rupiah($option->discount()) : null,
            '*Total bayar: '.ShippingQuote::rupiah($total).'*',
            'Pembayaran: *COD* (bayar saat paket diterima)',
            '',
            self::CLOSING,
        ], fn ($line) => $line !== null));

        $short = implode("\n", [
            'Untuk memastikan, pesanan *COD* kakak: '.implode(', ', $items).', dikirim ke '.$full.'. *Total bayar: '.ShippingQuote::rupiah($total).'* (bayar saat paket diterima).',
            '',
            self::CLOSING,
        ]);

        return ['status' => 'ok', 'text' => $text, 'short' => $short, 'input' => $input, 'total' => $total];
    }

    /** The AiDraft action of a check: written as SENT once the message really went out. */
    public static function action(array $composed): array
    {
        return ['type' => self::ACTION, 'input' => $composed['input'], 'result' => ['status' => 'menunggu_ok', 'total' => $composed['total'],
            'pesan' => 'Konfirmasi pesanan COD dikirim, total '.ShippingQuote::rupiah((int) $composed['total']).'. Pesanan dicatat setelah pembeli membalas OK/SESUAI.']];
    }

    /** Writes the check onto the lead, with the message it went out in: the last message the chat sent. */
    public static function apply(Lead $lead, array $action): array
    {
        // Closed meanwhile (a draft sent later, a parcel booked in between): no check waits for this order.
        if (ClosedOrder::closed($lead) && ($action['input']['pesanan_baru'] ?? false) !== true) {
            return ['status' => ClosedOrder::SAME, 'pesan' => 'Pesanan sudah closing; konfirmasi COD tidak dicatat.'];
        }

        $messageId = WaMessage::query()->where('conversation_id', $lead->conversation()->value('id'))->where('direction', 'out')->max('id');

        $lead->activities()->create([
            'type' => self::SENT,
            'body' => 'Pesan konfirmasi pesanan COD dikirim (total '.ShippingQuote::rupiah((int) ($action['result']['total'] ?? 0)).'). Pesanan dicatat setelah pembeli membalas OK/SESUAI.',
            'meta' => ['message_id' => $messageId !== null ? (int) $messageId : null, 'input' => array_diff_key((array) ($action['input'] ?? []), ['status' => 1]),
                'total' => $action['result']['total'] ?? null],
        ]);

        return ['status' => 'terkirim', 'pesan' => (string) ($action['result']['pesan'] ?? 'Konfirmasi pesanan COD dikirim.')];
    }

    /** The address as the parcel needs it: what the buyer wrote, then kecamatan, city, province and postal code unless already there. */
    private static function fullAddress(string $address, Lead $lead, array $input, ShippingQuote $quote): string
    {
        // The lead's postal code belongs to the lead's own address only, not to a new one the buyer just gave.
        $postal = $input['kode_pos'] ?? (trim($address) === trim((string) $lead->shipping_address) ? ((array) $lead->shipping_address_parts)['kode_pos'] ?? null : null);
        $has = fn ($p) => filled($p) && ! str_contains(mb_strtolower($address), mb_strtolower((string) $p));
        $full = implode(', ', [$address, ...array_filter([$input['kelurahan'] ?? null, $input['kecamatan'] ?? null, $quote->city, $quote->province], $has)]);

        return $has($postal) ? $full.' '.$postal : $full;
    }

    /** 6281234567890 as the buyer writes it: 081234567890. */
    private static function phone(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        if ($digits === '') {
            return null;
        }

        return str_starts_with($digits, '62') ? '0'.substr($digits, 2) : $digits;
    }
}
