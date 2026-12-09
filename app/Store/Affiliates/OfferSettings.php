<?php

namespace App\Store\Affiliates;

use App\Models\AffiliateProgram;
use Illuminate\Support\Carbon;

/**
 * "Tawarkan afiliasi ke pembeli" (Prompt BA), kept in affiliate_programs.offer: the agency's switch (off by default),
 * how many days after delivery, the daily limit and the text. The commission numbers in the text are never written
 * here: {komisi_terendah} and {komisi_tertinggi} are read from the programme's saved settings when the message goes.
 */
final class OfferSettings
{
    public const DEFAULT_DAYS_AFTER = 3;

    public const MAX_DAYS_AFTER = 30;

    public const DEFAULT_DAILY_LIMIT = 30;

    public const MAX_DAILY_LIMIT = 100;

    /** Only parcels delivered in this many days take part (the first run does not write to old buyers en masse). */
    public const LOOKBACK_DAYS = 90;

    /** Send window, agency time: from 08.00 to 20.00, Monday to Saturday. */
    public const FROM_HOUR = 8;

    public const UNTIL_HOUR = 20;

    public const DAYS = [1, 2, 3, 4, 5, 6];

    /** Minutes between two offers of one agency, so the number does not look like a broadcast. */
    public const GAP_MINUTES = 4;

    public const VARIABLES = ['nama', 'komisi_terendah', 'komisi_tertinggi', 'tautan'];

    public const DEFAULT_TEXT = "Halo kak {nama}, terima kasih sudah belanja di Quickers 🙏\nSemoga tas badmintonnya nyaman dipakai ya.\n\n"
        .'Kami punya program Quicker Partner: kakak bisa dapat komisi mulai Rp{komisi_terendah} tiap tas yang terjual lewat tautan kakak '
        ."(naik sampai Rp{komisi_tertinggi} per tas), gratis dan tanpa modal. Cukup bagikan tautan ke teman satu tim atau komunitas.\n\n"
        ."Info lengkap dan daftar: {tautan}\nKalau tidak tertarik, abaikan saja pesan ini, atau balas STOP agar kami tidak mengirim lagi.";

    /** Promises of income and third-party short links are refused in the text. */
    private const FORBIDDEN = '/\b(?:pasti|dijamin|jaminan|jutaan|juta(?:an)?\s+per|penghasilan\s+tetap|passive\s+income)\b|\b(?:bit\.ly|s\.id|tinyurl\.com|t\.co|cutt\.ly|shorturl\.at|rebrand\.ly|ow\.ly|is\.gd|lnkd\.in|wa\.link|linktr\.ee)\b/iu';

    private function __construct(
        public readonly bool $enabled,
        public readonly int $daysAfter,
        public readonly int $dailyLimit,
        public readonly string $text,
        public readonly ?Carbon $enabledAt,
    ) {}

    public static function of(?AffiliateProgram $program): self
    {
        $s = (array) ($program?->offer ?? []);

        return new self(
            (bool) ($s['enabled'] ?? false),
            self::daysAfter($s['days_after'] ?? null),
            self::dailyLimit($s['daily_limit'] ?? null),
            self::text($s['text'] ?? null),
            filled($s['enabled_at'] ?? null) ? Carbon::parse($s['enabled_at']) : null,
        );
    }

    /** @return array<string, mixed> for the form */
    public function toArray(): array
    {
        return ['enabled' => $this->enabled, 'days_after' => $this->daysAfter, 'daily_limit' => $this->dailyLimit, 'text' => $this->text];
    }

    /**
     * What to store from the form; switching on (from off) stamps enabled_at.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function clean(array $state, ?AffiliateProgram $program): array
    {
        $before = self::of($program);
        $enabled = (bool) ($state['enabled'] ?? false);

        return [
            'enabled' => $enabled,
            'days_after' => self::daysAfter($state['days_after'] ?? null),
            'daily_limit' => self::dailyLimit($state['daily_limit'] ?? null),
            'text' => self::text($state['text'] ?? null),
            'enabled_at' => $enabled ? ($before->enabled && $before->enabledAt ? $before->enabledAt : now())->toIso8601String() : null,
        ];
    }

    /** @return list<string> what is wrong with the text, in the owner's words */
    public static function problems(string $text): array
    {
        $problems = [];
        preg_match_all('/\{\s*([^{}]+?)\s*\}/u', $text, $m);
        $unknown = array_values(array_unique(array_filter($m[1], fn ($v) => ! in_array(mb_strtolower($v), self::VARIABLES, true))));

        if ($unknown !== []) {
            $problems[] = 'Variabel tidak dikenal: {'.implode('}, {', $unknown).'}. Yang bisa dipakai: {'.implode('}, {', self::VARIABLES).'}.';
        }

        if (! str_contains($text, '{tautan}')) {
            $problems[] = 'Teks harus memuat {tautan} (halaman /afiliasi toko).';
        }

        if (preg_match(self::FORBIDDEN, $text, $hit) === 1) {
            $problems[] = 'Hapus "'.$hit[0].'": tanpa janji penghasilan dan tanpa tautan pendek pihak ketiga.';
        }

        if (preg_match('/https?:\/\//i', $text) === 1) {
            $problems[] = 'Jangan menulis tautan sendiri; pakai {tautan}.';
        }

        return $problems;
    }

    private static function daysAfter(mixed $value): int
    {
        return is_numeric($value) ? max(1, min(self::MAX_DAYS_AFTER, (int) $value)) : self::DEFAULT_DAYS_AFTER;
    }

    private static function dailyLimit(mixed $value): int
    {
        return is_numeric($value) ? max(1, min(self::MAX_DAILY_LIMIT, (int) $value)) : self::DEFAULT_DAILY_LIMIT;
    }

    private static function text(mixed $value): string
    {
        $text = trim((string) $value);

        return $text === '' ? self::DEFAULT_TEXT : mb_substr($text, 0, 1500);
    }
}
