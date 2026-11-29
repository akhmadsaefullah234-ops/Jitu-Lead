<?php

namespace App\Leads;

/**
 * When a shipping address reaches the door. With an RT/RW the house number and the landmark are optional: they
 * never hold an order or a resi. Without one (a dusun or kampung address, or an RT/RW written as 0 or 000/000) the
 * courier needs a house number or a landmark ("dekat masjid"), so the address is "belum lengkap" until one is given:
 * resi otomatis skips it, "Buat resi" asks for it, and the chat extraction marks it.
 *
 * Used by the form rule "landmark_if_no_rt" (App\LeadForms\FormFields), AutoShipments, Shipments, ChatShippingDetails
 * and the AI's order check (App\Ai\ShopTools).
 */
class AddressCheck
{
    public const MESSAGE = 'Isi nomor rumah atau patokan karena alamat tanpa RT/RW.';

    /** What the lead list and resi otomatis say. */
    public const PROBLEM = 'alamat tanpa RT/RW belum ada nomor rumah atau patokan';

    /** An RT/RW in a text ("RT 3 RW 5", "RT/RW 003/005", "Rt.01/02"). */
    public const RT_RW_PATTERN = '/\bRT\s*\/\s*RW\.?\s*[:.]?\s*\d{1,3}\s*[\/\-.]\s*\d{1,3}\b|\bRT\.?\s*[:.]?\s*\d{1,3}(?:\s*(?:[\/,\-]\s*|\s+)(?:RW\.?\s*[:.]?\s*)?\d{1,3})?\b/iu';

    /**
     * What the order form writes in front of the buyer's own RT/RW box ("RT/RW 1 rw 02"), and the value after it, up to
     * the next comma or bracket (App\LeadForms\FormFields::address).
     */
    public const RT_RW_LABELLED = '/\bRT\s*\/\s*RW\b\.?\s*:?\s*([^,()]*)/iu';

    /** A house number, a block, a gang or a landmark word ("No 31", "No. 12 samping KTR pos", "Blok C", "dekat masjid"). */
    public const HOUSE_OR_LANDMARK = '/\b(?:no|nomor|nmr)\.?\s*\d+|\bblok\s*\w+|\b(?:dekat|depan|samping|sebelah|belakang|seberang|patokan|gang|gg|ancer)\b/iu';

    /**
     * An RT/RW as buyers type it, written the one way: "001/002", or "008" for an RT alone. Null when it is none:
     * empty, "-", 0, 000/000, or something else written in the box ("No 31" is a house number, see houseInRtRw()).
     *
     * Read: "1 rw 02", "RT/RW RT 22", "RT.02/ RW. 43", "003/\001", "O2/03" (the letter O for a zero), an RT alone
     * ("001", "8", "36") and four digits "0605" (RT 06, RW 05).
     */
    public static function rtRw(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $v = trim((string) $value);
        // The letter O typed for a zero next to a digit ("O2/03"); "No 31" keeps its o.
        $v = (string) preg_replace('/(?<=\d)[oO]|(?<![\p{L}])[oO](?=\d)/u', '0', $v);
        // The words RT, RW and RT/RW ("RT.02/ RW. 43", "1 rw 02", "RT/RW RT 22").
        $v = (string) preg_replace('/(?<![\p{L}])(?:rt\s*[\/.\-]?\s*rw|rt|rw)(?![\p{L}])\.?\s*[:.]?/iu', ' ', $v);
        $v = ltrim(str_replace('\\', '/', $v), " \t:.,-/");

        if (preg_match('/^(\d{1,3})\s*(?:[\/\-.,]+\s*|\s+)(\d{1,3})(?!\d)/u', $v, $m)) {
            [$rt, $rw] = [$m[1], $m[2]];
        } elseif (preg_match('/^(\d{2})(\d{2})(?!\d)/', $v, $m)) {
            [$rt, $rw] = [$m[1], $m[2]];
        } elseif (preg_match('/^(\d{1,3})(?!\d)/', $v, $m)) {
            [$rt, $rw] = [$m[1], null];
        } else {
            return null;
        }

        if (preg_match('/[1-9]/', $rt.$rw) !== 1) {
            return null;
        }

        $pad = fn (string $n) => str_pad($n, 3, '0', STR_PAD_LEFT);

        return $pad($rt).($rw !== null ? '/'.$pad($rw) : '');
    }

    /** "RT/RW" with the numbers after it ("RT/RW 1 rw 02"), taken out before a text is searched for a house number. */
    private const RT_RW_LABEL_AND_NUMBERS = '/\bRT\s*\/\s*RW\b\.?(?:\s*(?:rt|rw)(?![\p{L}])\.?|[\s\d\/\\\\\-.:])*/iu';

    /** Whether an RT/RW value really is one: something other than empty, "-", 0, 000 or 000/000 (see rtRw()). */
    public static function hasRtRw(mixed $rtRw): bool
    {
        return self::rtRw($rtRw) !== null;
    }

    /** What a buyer wrote in the RT/RW box is a house number or a landmark instead ("No 31", "No. 12 samping KTR pos"). */
    public static function houseInRtRw(mixed $rtRw): bool
    {
        return is_scalar($rtRw) && ! self::hasRtRw($rtRw) && preg_match(self::HOUSE_OR_LANDMARK, (string) $rtRw) === 1;
    }

    /**
     * An address split in parts (shipping_address_parts, a form answer) lacks the house number or landmark it needs:
     * no real RT/RW, no house number, no landmark. A house number or landmark typed in the RT/RW box counts as one.
     */
    public static function needsLandmark(array $parts): bool
    {
        $filled = fn (string $key) => is_scalar($parts[$key] ?? null) && trim((string) $parts[$key]) !== '';

        return ! self::hasRtRw($parts['rt_rw'] ?? null) && ! self::houseInRtRw($parts['rt_rw'] ?? null) && ! $filled('house') && ! $filled('landmark');
    }

    /**
     * A lead's address lacks the house number or landmark it needs: by its parts, and (when given) its text, which may
     * hold the RT/RW or the house number the parts do not ("Jl. Mawar No. 5 RT 001/002, …").
     */
    public static function leadNeedsLandmark(?string $address, array $parts): bool
    {
        $address = (string) $address;

        return self::needsLandmark($parts) && ! self::textHasRtRw($address) && ! self::textHasLandmark($address);
    }

    /** @return ?string what the address still needs, as said to the agent */
    public static function problem(array $parts, ?string $address = null): ?string
    {
        return self::leadNeedsLandmark($address, $parts) ? self::MESSAGE : null;
    }

    /** The RT/RW written in an address text, when it is a real one. */
    public static function textHasRtRw(string $address): bool
    {
        // "RT/RW 1 rw 02", "RT/RW 0605": the order form's RT/RW box, read like the box itself.
        preg_match_all(self::RT_RW_LABELLED, $address, $labelled);

        foreach ($labelled[1] as $value) {
            if (self::hasRtRw($value)) {
                return true;
            }
        }

        preg_match_all(self::RT_RW_PATTERN, $address, $m);

        foreach ($m[0] as $found) {
            if (self::hasRtRw(preg_replace('/^\D+/', '', $found))) {
                return true;
            }
        }

        return false;
    }

    /** An address text names a dusun, dukuh or kampung. */
    public static function textHasDusun(string $address): bool
    {
        return preg_match('/\b(?:dusun|dsn|dukuh|kampung|kp|lingkungan|lingk)\b/iu', $address) === 1;
    }

    /**
     * An address text names a house number, a block, a gang or a landmark ("dekat masjid", "patokan …"), also one in
     * brackets the way the order form writes it ("Jambumete, (Tugu Aemar), Desa Bangunjiwo").
     */
    public static function textHasLandmark(string $address): bool
    {
        // A house number typed in the form's RT/RW box ("RT/RW No 31").
        preg_match_all(self::RT_RW_LABELLED, $address, $labelled);

        foreach ($labelled[1] as $value) {
            if (self::houseInRtRw($value)) {
                return true;
            }
        }

        // RT/RW, postal codes and "Dusun 2" are numbers that are not a house number.
        $rest = preg_replace([self::RT_RW_LABEL_AND_NUMBERS, self::RT_RW_PATTERN, '/\b\d{5}\b/', '/\b(?:dusun|dsn|dukuh|kampung|kp|rw|rt|lingkungan|lingk)\.?\s*\d{1,3}\b/iu'], ' ', $address);

        return preg_match(self::HOUSE_OR_LANDMARK, $rest) === 1 || preg_match('/\b\d{1,4}[a-z]?\b(?!\s*\d)|\([^()]*\p{L}{3,}[^()]*\)/iu', $rest) === 1;
    }
}
