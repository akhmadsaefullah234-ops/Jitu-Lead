<?php

namespace App\Ai;

/**
 * Reads the amounts a person wrote in an order's details by hand (Prompt AB): "Ongkir Rp45.000", "Diskon 20rb",
 * "Total: Rp 213.000". An amount counts only when it is clear: one value after its word, the same however often
 * it is repeated, within a few characters of its word on the same line. "Diskon ongkir" is a discount. Anything else is
 * null, and nothing is guessed.
 */
final class CsDetails
{
    private const WORDS = [
        'total' => '(?:grand\\s*total|total|jumlah\\s*bayar)',
        'ongkir' => '(?:ongkir|ongkos\\s*kirim|biaya\\s*kirim)',
        'diskon' => '(?:diskon|potongan|disc|subsidi)',
    ];

    /** How far after its word an amount may stand ("Ongkir JNE REG: Rp44.000"). */
    private const REACH = 30;

    /**
     * The amounts, and (Prompt AD) the way of paying, product and variant when the message says them plainly:
     * "COD" or "transfer" (not both), "Produk: Tas Badminton", "Warna: Hitam".
     *
     * @return array{total: ?int, ongkir: ?int, diskon: ?int, pembayaran: ?string, produk: ?string, varian: ?string}
     */
    public static function read(string $text): array
    {
        return ['total' => self::amount($text, 'total'), 'ongkir' => self::amount($text, 'ongkir'), 'diskon' => self::amount($text, 'diskon'),
            'pembayaran' => self::payment($text), 'produk' => self::labelled($text, '(?:produk|item|barang|pesanan)'), 'varian' => self::labelled($text, '(?:varian|warna|ukuran|size)')];
    }

    /** "cod" or "transfer" when the message names exactly one of them. */
    public static function payment(string $text): ?string
    {
        $cod = (bool) preg_match('/\bcod\b|bayar\s+di\s+tempat/iu', $text);
        $transfer = (bool) preg_match('/\btransfer\b|\btf\b/iu', $text);

        return $cod === $transfer ? null : ($cod ? 'cod' : 'transfer');
    }

    /** The value of a "Label: value" line, once. */
    private static function labelled(string $text, string $label): ?string
    {
        if (preg_match_all('/^\s*[-*•]?\s*'.$label.'\s*:\s*(.+?)\s*$/imu', $text, $m) !== 1) {
            return null;
        }

        $value = trim((string) preg_replace('/\s+/u', ' ', $m[1][0]), " \t*_");

        return $value === '' ? null : mb_substr($value, 0, 120);
    }

    /** The total a person's message names, when it names exactly one. */
    public static function total(string $text): ?int
    {
        return self::amount($text, 'total');
    }

    /**
     * The shipping the buyer pays (Prompt AC): "Ongkir Rp44.000, diskon ongkir Rp30.000" is Rp14.000. The shipping
     * discount is taken off once: when the message also names the shipping after the discount ("ongkir Rp44.000,
     * diskon ongkir Rp30.000, jadi ongkir Rp14.000"), that one is it. A discount with no word for shipping ("diskon
     * 20rb") is the products', and leaves the shipping as written. "Gratis ongkir" without an amount is Rp0. Null when
     * the message does not say it clearly.
     */
    public static function paidShipping(string $text): ?int
    {
        $values = self::amounts($text, 'ongkir');
        $discount = self::amounts($text, 'diskon_ongkir');
        $discount = count($discount) === 1 ? $discount[0] : (count($discount) > 1 ? false : null);

        if ($discount === false) {
            return null;
        }

        if ($discount === null && preg_match('/\b(?:free|gratis)\s+(?:ongkir|ongkos\s*kirim)\b/iu', $text)) {
            return 0;
        }

        if (count($values) === 1) {
            return $discount === null ? $values[0] : ($discount <= $values[0] ? $values[0] - $discount : null);
        }

        // Before and after the discount, both written: the smaller one, when the discount is their difference.
        if (count($values) === 2 && $discount !== null && max($values) - $discount === min($values)) {
            return min($values);
        }

        return null;
    }

    private static function amount(string $text, string $word): ?int
    {
        $values = self::amounts($text, $word);

        return count($values) === 1 ? $values[0] : null;
    }

    /**
     * Every different amount written after the word. "diskon_ongkir" is only a discount on the shipping ("diskon
     * ongkir Rp30.000"); for the other words such a discount counts as "diskon".
     *
     * @return list<int>
     */
    private static function amounts(string $text, string $word): array
    {
        $words = self::WORDS;
        $phrase = '/\b(?:diskon|potongan|subsidi|free|gratis)\s+(?:ongkir|ongkos\s*kirim)\b/iu';

        if ($word === 'diskon_ongkir') {
            // Its own word, so "diskon 20rb" (the products') is told apart from "diskon ongkir 30rb".
            $words['diskon_ongkir'] = 'diskonongkir';
            $text = (string) preg_replace($phrase, 'diskonongkir', $text);
        } else {
            // "Diskon ongkir", "potongan ongkir", "free ongkir": a discount, not the shipping.
            $text = (string) preg_replace($phrase, 'diskon', $text);
        }

        $any = '/\b(?:'.implode('|', $words).')\b/iu';

        if (! preg_match_all($any, $text, $hits, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $values = [];

        foreach ($hits[0] as $k => [$found, $at]) {
            if (! preg_match('/^'.$words[$word].'$/iu', $found)) {
                continue;
            }

            // Only what stands between this word and the next one (or the end of the line), close to the word.
            $start = $at + strlen($found);
            $end = $hits[0][$k + 1][1] ?? strlen($text);
            $segment = mb_strcut($text, $start, $end - $start);
            $segment = explode("\n", $segment)[0];

            if (preg_match_all('/([0-9][0-9.,]*)\s*(rb|ribu|k|jt|juta)?\b/iu', $segment, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($m as $hit) {
                    if ($hit[0][1] > self::REACH) {
                        break;
                    }

                    if (($value = self::value($hit[1][0], $hit[2][0] ?? '')) !== null) {
                        $values[] = $value;

                        break;
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($values, fn (int $v) => $v > 0)));
    }

    /** "213.000" 213000, "213,000" 213000, "45rb" 45000, "1,2jt" 1200000; a bare "213" without a unit is not money. */
    private static function value(string $digits, string $unit): ?int
    {
        $unit = mb_strtolower($unit);
        $digits = rtrim($digits, '.,');
        $multiplier = match ($unit) {
            'rb', 'ribu', 'k' => 1000,
            'jt', 'juta' => 1000000,
            default => 1,
        };

        if ($multiplier > 1) {
            $number = (float) str_replace(',', '.', str_replace('.', '', preg_match('/,\d{1,2}$/', $digits) ? $digits : str_replace(',', '', $digits)));

            return (int) round($number * $multiplier);
        }

        // Thousands written with dots or commas: 213.000, 1.250.000, 213,000.
        if (preg_match('/^\d{1,3}(?:[.,]\d{3})+$/', $digits)) {
            return (int) preg_replace('/\D/', '', $digits);
        }

        return preg_match('/^\d{4,}$/', $digits) ? (int) $digits : null;
    }
}
