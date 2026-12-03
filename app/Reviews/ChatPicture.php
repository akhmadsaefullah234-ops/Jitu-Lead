<?php

namespace App\Reviews;

use App\Models\Lead;
use App\Models\WaMessage;
use App\Support\CurrentTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Draws the chosen messages of a chat as one picture (Prompt AG, a "Gambar chat" review): buyer's bubbles left,
 * the shop's right, like a chat. Made by the system from the stored text, never a real screenshot, so the buyer's
 * name, number, address and resi are hidden first (ReviewText::mask) and nothing else from the screen shows.
 * Pictures and other media in the selection appear as a "[Foto]"-style line. PNG on the private disk.
 */
final class ChatPicture
{
    private const WIDTH = 720;

    private const PAD = 28;

    private const BUBBLE_MAX = 500;

    private const SIZE = 17;

    private const LINE = 26;

    /**
     * @param  Collection<int, WaMessage>  $messages  in chat order
     * @return string path on the local disk
     */
    public static function draw(Collection $messages, ?Lead $lead, string $shopName, int $tenantId): string
    {
        if (! function_exists('imagettftext')) {
            throw new RuntimeException('GD dengan FreeType dibutuhkan untuk membuat gambar chat.');
        }

        $font = resource_path('fonts/DejaVuSans.ttf');
        $bold = resource_path('fonts/DejaVuSans-Bold.ttf');
        $names = [];
        $tz = app(CurrentTenant::class)->get()?->timezone ?: (string) config('app.timezone');
        $bubbles = $messages->map(function (WaMessage $m) use ($lead, $names, $font, $tz) {
            $text = $m->type === 'text' ? (string) $m->body : trim(self::mediaLabel($m->type).' '.(string) $m->body);
            $text = self::drawable(ReviewText::mask(trim($text) !== '' ? $text : self::mediaLabel($m->type), $lead, $names));

            return ['in' => $m->direction === 'in', 'lines' => self::wrap($text, $font), 'time' => $m->sent_at?->timezone($tz)->format('H:i') ?? ''];
        })->filter(fn ($b) => $b['lines'] !== [])->values();

        $header = 70;
        $height = $header + self::PAD + $bubbles->sum(fn ($b) => count($b['lines']) * self::LINE + 40 + 14) + self::PAD + 30;
        $image = imagecreatetruecolor(self::WIDTH, (int) $height);
        $bg = imagecolorallocate($image, 236, 229, 221);
        $headBg = imagecolorallocate($image, 7, 94, 84);
        $white = imagecolorallocate($image, 255, 255, 255);
        $mine = imagecolorallocate($image, 217, 253, 211);
        $ink = imagecolorallocate($image, 17, 24, 39);
        $muted = imagecolorallocate($image, 107, 114, 128);
        imagefilledrectangle($image, 0, 0, self::WIDTH, (int) $height, $bg);
        imagefilledrectangle($image, 0, 0, self::WIDTH, $header, $headBg);
        imagettftext($image, 18, 0, self::PAD, 44, $white, $bold, 'Ulasan pembeli · '.ReviewText::initials($lead?->name));

        $y = $header + self::PAD;

        foreach ($bubbles as $b) {
            $textWidth = max(array_map(fn ($l) => self::width($l, $font), $b['lines']));
            $w = min(self::BUBBLE_MAX + 28, max($textWidth + 28, 90));
            $h = count($b['lines']) * self::LINE + 40;
            $x = $b['in'] ? self::PAD : self::WIDTH - self::PAD - $w;
            self::rounded($image, $x, $y, $x + $w, $y + $h, 12, $b['in'] ? $white : $mine);

            foreach ($b['lines'] as $i => $line) {
                imagettftext($image, self::SIZE, 0, $x + 14, $y + 28 + $i * self::LINE, $ink, $font, $line);
            }

            imagettftext($image, 12, 0, $x + $w - 14 - self::width($b['time'], $font, 12), $y + $h - 10, $muted, $font, $b['time']);
            $y += $h + 14;
        }

        imagettftext($image, 12, 0, self::PAD, (int) $height - 16, $muted, $font, Str::limit(self::drawable('Dari chat asli '.$shopName.'. Nama, nomor, alamat, resi disembunyikan.'), 88));

        ob_start();
        imagepng($image, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        $path = 'reviews/'.$tenantId.'/'.Str::uuid().'.png';
        Storage::disk('local')->put($path, $png);

        return $path;
    }

    /** Without emoji and other signs the bundled font cannot draw (they would show as broken characters). */
    private static function drawable(string $text): string
    {
        $text = preg_replace('/[\x{10000}-\x{10FFFF}\x{2600}-\x{27BF}\x{FE00}-\x{FE0F}\x{200D}\x{20E3}]/u', '', $text) ?? $text;

        return trim(preg_replace('/[ \t]{2,}/u', ' ', $text) ?? $text);
    }

    public static function mediaLabel(string $type): string
    {
        return match ($type) {
            'image' => '[Foto]', 'video' => '[Video]', 'audio' => '[Voice note]', 'sticker' => '[Stiker]', 'document' => '[Dokumen]', 'location' => '[Lokasi]',
            default => $type === 'text' ? '' : '[Pesan]',
        };
    }

    /** @return list<string> */
    private static function wrap(string $text, string $font): array
    {
        $lines = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $paragraph) {
            $line = '';

            foreach (preg_split('/\s+/u', trim($paragraph)) ?: [] as $word) {
                $try = $line === '' ? $word : $line.' '.$word;

                if ($line !== '' && self::width($try, $font) > self::BUBBLE_MAX) {
                    $lines[] = $line;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }

            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return array_slice($lines, 0, 40);
    }

    private static function width(string $text, string $font, int $size = self::SIZE): int
    {
        $box = imagettfbbox($size, 0, $font, $text);

        return $box === false ? 0 : abs($box[2] - $box[0]);
    }

    private static function rounded(\GdImage $image, int $x1, int $y1, int $x2, int $y2, int $r, int $color): void
    {
        imagefilledrectangle($image, $x1 + $r, $y1, $x2 - $r, $y2, $color);
        imagefilledrectangle($image, $x1, $y1 + $r, $x2, $y2 - $r, $color);

        foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy]) {
            imagefilledellipse($image, $cx, $cy, $r * 2, $r * 2, $color);
        }
    }
}
