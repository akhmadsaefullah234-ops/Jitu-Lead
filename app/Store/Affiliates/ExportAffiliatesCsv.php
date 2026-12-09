<?php

namespace App\Store\Affiliates;

use App\Filament\Resources\Affiliates\AffiliateResource;
use App\Models\Affiliate;
use App\Models\AffiliateProgram;
use Illuminate\Database\Eloquent\Builder;

/**
 * Afiliasi > Ekspor CSV (Prompt AY): the members with their numbers. No payout account and no phone number: the
 * account is only on the "Siap bayar" list.
 */
final class ExportAffiliatesCsv
{
    /** @param  Builder<Affiliate>  $query  the list's filtered query */
    public function __invoke(Builder $query, $out): void
    {
        $settings = AffiliateProgram::current()->settings();
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Nama panggilan', 'Kode', 'Status', 'Kanal', 'Tingkat bulan ini', 'Paket bulan ini', 'Klik', 'Pesanan', 'Paket diterima', 'Komisi menunggu', 'Komisi sah', 'Komisi dibayar', 'Gabung']);

        AffiliateResource::withTotals($query->clone()->getModel()->newQuery()->whereIn('affiliates.id', $query->clone()->select('affiliates.id')))
            ->orderBy('affiliates.id')->chunk(200, function ($rows) use ($out, $settings) {
                foreach ($rows as $a) {
                    fputcsv($out, [
                        self::safe($a->nickname), $a->code, Affiliate::STATUSES[$a->status] ?? $a->status, Affiliate::CHANNELS[$a->channel] ?? '',
                        $settings->tier((int) $a->month_count)['name'], (int) $a->month_count, (int) $a->clicks_count, (int) $a->orders_count, (int) $a->delivered_count,
                        (int) $a->pending_sum, (int) $a->approved_sum, (int) $a->paid_sum, $a->created_at?->timezone(config('app.timezone'))->format('Y-m-d'),
                    ]);
                }
            });
    }

    /** A cell a spreadsheet would read as a formula starts with a quote. */
    private static function safe(?string $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@'], true) ? "'".$value : $value;
    }
}
