<?php

namespace App\Reviews;

use App\Models\Lead;
use App\Models\Shipment;

/**
 * Reading buyers' words for Review Pelanggan (Prompt AG): what is praise, what is a complaint, what carries an
 * address or payment detail, what is a doubting question, and hiding a buyer's name, number, address and resi.
 * Deliberately cautious: a message in doubt is not a candidate (an admin can still add it by hand).
 */
final class ReviewText
{
    private const POSITIVE = '/(?<![\p{L}])(?:bagus|bgus|bgs|mantap|mantab|mantul|mantep|keren|puas|suka|sukaa+|recommended|rekomen\w*|recomended|sesuai|nyaman|enak|adem|cakep|cantik|ganteng|kece|top|original|ori|love|awet|kuat|rapi|rapih|cepat sampai|cepet sampe|terbaik|the best|worth|sempurna|best)(?![\p{L}])|👍|😍|❤|🥰|🔥|💯|⭐/iu';

    private const COMPLAINT = '/(?<![\p{L}])(?:rusak|cacat|kecewa|mengecewakan|tidak sesuai|tdk sesuai|gak sesuai|ga sesuai|nggak sesuai|ngga sesuai|enggak sesuai|kurang|salah|retur|refund|komplain|komplen|jelek|palsu|kw|kawe|lecet|sobek|robek|bau|luntur|belum sampai|blm sampai|belum sampe|telat|lama banget|nipu|penipu|tipu|batal|kapok|zonk|parah|kecil banget|kebesaran|kekecilan|bolong|pudar|patah|tidak bisa|gak bisa|ga bisa|nggak bisa|ganti|tukar|kembalikan|balikin|jangan|gimana sih|kok)(?![\p{L}])|😡|😠|😤|😞|😢|😭|👎/iu';

    private const SENSITIVE = '/(?<![\p{L}])(?:transfer|tf|trf|bukti|rekening|rek|norek|no rek|bayar|bayarnya|pembayaran|lunas|dana|ovo|gopay|shopeepay|qris|struk|nota|resi|no resi|alamat|alamatnya|kirim ke|ongkir|cod|invoice|va|virtual account|label)(?![\p{L}])/iu';

    private const ADDRESS_LINE = '/(?<![\p{L}])(?:jl|jln|jalan|gg|gang|rt|rw|blok|perum|perumahan|komplek|kompleks|kel|kelurahan|kec|kecamatan|kab|kabupaten|desa|dusun|kode\s*pos|kodepos|no\.?\s*\d+)(?![\p{L}])|\b\d{5}\b/iu';

    private const DOUBT = '/(?<![\p{L}])(?:ori|original|asli|kw|palsu)(?:\s+(?:gak|ga|nggak|ngga|tidak|bukan|kah|kan|kak|ka|kk|min|gan|sis|ya|gk|engga|enggak))*\s*\?|(?:beneran|benar|bener)\s+(?:ori|original|asli|bagus)|bahan\w*\s+(?:bagus|gimana|gmn|kayak apa|seperti apa|apa|tebal|tipis|adem|panas|nyaman)|kualitas\w*\s+(?:bagus|gimana|gmn|oke|ok|apa)|takut\s+(?:tidak|tdk|gak|ga|nggak|ngga|enggak)\s+(?:sesuai|bagus|pas|cocok|ori|original|asli)|takut\s+(?:kecewa|zonk|beda|ketipu|tertipu|dibohongi|nyesel|nyesal)|(?:ada|punya)\s+(?:testimoni|testi|review|ulasan)|(?:testimoni|testimonial|testi|review|ulasan)\w*\s*(?:nya)?\s*(?:ada|dong|kak|min|\?)|(?:ada|udah|sudah|udh)\s+(?:yang|yg)\s+(?:beli|pakai|pake|order)|(?:amanah|terpercaya|trusted|aman)\s*(?:gak|ga|nggak|ngga|tidak|kah|kan)?\s*\?|(?:sesuai|sama)\s+(?:gak|ga|nggak|ngga|tidak|dengan|sama)?\s*(?:foto|gambar)(?:nya)?\s*\?/iu';

    public static function positive(string $text): bool
    {
        return preg_match(self::POSITIVE, $text) === 1;
    }

    public static function complaint(string $text): bool
    {
        return preg_match(self::COMPLAINT, $text) === 1;
    }

    /** Payment, proof, resi, label or address words, or an address-like line: never a candidate. */
    public static function sensitive(string $text): bool
    {
        return preg_match(self::SENSITIVE, $text) === 1 || preg_match(self::ADDRESS_LINE, $text) === 1 || self::hasPhone($text);
    }

    /** A buyer unsure about buying: "ori kak?", "bahannya bagus?", "takut tidak sesuai", "ada testimoni?". */
    public static function doubt(string $text): bool
    {
        return preg_match(self::DOUBT, $text) === 1;
    }

    /** Praise worth showing an admin: positive, no complaint, no question, nothing sensitive, at least a few letters. */
    public static function praise(string $text): bool
    {
        $text = trim($text);

        return mb_strlen($text) >= 6 && ! str_contains($text, '?') && self::positive($text) && ! self::complaint($text) && ! self::sensitive($text);
    }

    public static function hasPhone(string $text): bool
    {
        return preg_match('/\+?\d[\d\s.\-]{7,}\d/u', $text) === 1;
    }

    /**
     * The text with the buyer's name, phone numbers, e-mail addresses, resi numbers and address lines hidden.
     *
     * @param  list<string>  $names  other names to hide (the chat's display name)
     */
    public static function mask(string $text, ?Lead $lead = null, array $names = []): string
    {
        $text = preg_replace('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u', '[email disembunyikan]', $text) ?? $text;

        foreach (self::resiOf($lead) as $resi) {
            $text = str_ireplace($resi, '[resi disembunyikan]', $text);
        }

        $text = preg_replace('/\+?\d[\d\s.\-]{7,}\d/u', '•••• ••••', $text) ?? $text;
        // A resi-like code: letters and digits, ten or more.
        $text = preg_replace('/\b(?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z])[A-Z0-9]{10,}\b/iu', '[resi disembunyikan]', $text) ?? $text;

        foreach (self::addressPieces($lead) as $piece) {
            $text = str_ireplace($piece, '[alamat disembunyikan]', $text);
        }

        $text = implode("\n", array_map(fn (string $line) => preg_match(self::ADDRESS_LINE, $line) === 1 ? '[alamat disembunyikan]' : $line, preg_split('/\R/u', $text) ?: []));

        foreach (self::nameWords($lead, $names) as $word) {
            $text = preg_replace('/(?<![\p{L}])'.preg_quote($word, '/').'(?![\p{L}])/iu', mb_substr($word, 0, 1).'***', $text) ?? $text;
        }

        return $text;
    }

    /** "Sari Wulandari" → "S*** W***": how a buyer is named on a review. */
    public static function initials(?string $name): string
    {
        $parts = array_filter(preg_split('/\s+/u', trim((string) $name)) ?: [], fn ($p) => $p !== '');

        return $parts === [] ? 'Pembeli' : implode(' ', array_map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)).'***', array_slice($parts, 0, 2)));
    }

    /** @return list<string> */
    private static function resiOf(?Lead $lead): array
    {
        if ($lead === null) {
            return [];
        }

        $awbs = Shipment::query()->withoutGlobalScope('tenant')->where('lead_id', $lead->getKey())->whereNotNull('awb')->pluck('awb')->all();

        return array_values(array_filter(array_unique([...$awbs, (string) $lead->tracking_number]), fn ($r) => mb_strlen((string) $r) >= 6));
    }

    /** @return list<string> the street and the smaller parts of the buyer's address (not the city: it is not personal) */
    private static function addressPieces(?Lead $lead): array
    {
        if ($lead === null) {
            return [];
        }

        $parts = (array) $lead->shipping_address_parts;
        $pieces = [(string) $lead->shipping_address, (string) ($parts['street'] ?? ''), (string) ($parts['kelurahan'] ?? ''), (string) ($parts['desa'] ?? '')];

        return array_values(array_filter(array_unique($pieces), fn ($p) => mb_strlen(trim($p)) >= 5));
    }

    /** @return list<string> */
    private static function nameWords(?Lead $lead, array $names): array
    {
        $words = [];

        foreach ([(string) $lead?->name, ...$names] as $name) {
            foreach (preg_split('/\s+/u', trim($name)) ?: [] as $w) {
                $w = trim($w, ".,'\"()");

                if (mb_strlen($w) >= 3 && ! in_array(mb_strtolower($w), ['kak', 'kakak', 'bapak', 'ibu', 'mas', 'mbak', 'pak', 'bu'], true)) {
                    $words[] = $w;
                }
            }
        }

        // Longer words first, so "Wulandari" is hidden before "Wulan".
        usort($words, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return array_values(array_unique($words));
    }
}
