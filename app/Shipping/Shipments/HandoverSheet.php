<?php

namespace App\Shipping\Shipments;

use App\Filament\Resources\Shipments\ShipmentResource;
use App\Models\Shipment;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use setasign\Fpdi\Fpdi;

/**
 * "Tanda terima serah paket ke kurir" (Pengiriman > Unduh, Prompt BB): one A4 PDF with the parcels handed over on a
 * day (resi made or label printed that day, not cancelled, booked here or linked), one row per parcel with a
 * column for the courier's initials, and signature boxes at the end. No phone numbers or addresses on it.
 */
final class HandoverSheet
{
    /** The parcels of $day (agency time) in $query, optionally of one courier, by courier then resi date. */
    public static function parcels(Builder $query, CarbonImmutable $day, ?string $courier = null): Collection
    {
        $start = $day->startOfDay()->setTimezone(config('app.timezone'));
        $end = $day->endOfDay()->setTimezone(config('app.timezone'));

        return $query->where('state', Shipment::SHIPPED)->whereNotNull('awb')
            ->where(fn (Builder $q) => $q->whereBetween('shipments.created_at', [$start, $end])->orWhereBetween('printed_at', [$start, $end]))
            ->when(filled($courier), fn (Builder $q) => $q->where('courier', $courier))
            ->with('lead:id,name,variant,quantity,order_items,property_id', 'lead.property:id,name')
            ->orderBy('courier')->orderBy('shipments.created_at')->get();
    }

    /** @param  Collection<int, Shipment>  $parcels */
    public static function pdf(Collection $parcels, Tenant $tenant, CarbonImmutable $day, ?string $courier = null): string
    {
        $pdf = new Fpdi;
        $pdf->SetAutoPageBreak(true, 14);
        $pdf->AddPage('P', 'A4');
        $pdf->SetFont('Helvetica', 'B', 14);
        $pdf->Cell(0, 8, self::latin('Tanda terima serah paket ke kurir'), 0, 1);
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->Cell(0, 5, self::latin($tenant->name.' · '.$day->translatedFormat('l, d F Y').($courier ? ' · '.$courier : '').' · '.$parcels->count().' paket'), 0, 1);
        $pdf->Ln(3);

        $cols = [['No', 9], ['Resi', 40], ['Kurir', 28], ['Penerima', 40], ['Isi paket', 37], ['COD', 20], ['Paraf kurir', 16]];
        $head = function () use ($pdf, $cols) {
            $pdf->SetFont('Helvetica', 'B', 8);
            $pdf->SetFillColor(243, 244, 246);
            foreach ($cols as [$label, $w]) {
                $pdf->Cell($w, 7, $label, 1, 0, 'L', true);
            }
            $pdf->Ln();
            $pdf->SetFont('Helvetica', '', 8);
        };
        $head();

        foreach ($parcels->values() as $n => $parcel) {
            if ($pdf->GetY() > 270) {
                $pdf->AddPage('P', 'A4');
                $head();
            }

            $row = [
                (string) ($n + 1), (string) $parcel->awb, (string) ($parcel->courier ?: '-'), (string) ($parcel->lead?->name ?: '-'),
                $parcel->lead ? ShipmentResource::items($parcel) : '-',
                $parcel->is_cod ? 'Rp'.number_format((int) $parcel->cod_amount, 0, ',', '.') : '-', '',
            ];

            foreach ($cols as $c => [, $w]) {
                $pdf->Cell($w, 8, self::fit($pdf, self::latin($row[$c]), $w - 1.5), 1);
            }
            $pdf->Ln();
        }

        if ($parcels->isEmpty()) {
            $pdf->Cell(0, 8, self::latin('Tidak ada paket pada tanggal ini.'), 1, 1);
        }

        $pdf->Ln(6);
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->Cell(0, 5, self::latin('Jumlah paket diserahkan: '.$parcels->count().'      Jam serah: ............'), 0, 1);
        $pdf->Ln(4);
        $y = $pdf->GetY();
        $pdf->Cell(90, 5, self::latin('Diserahkan oleh ('.$tenant->name.')'), 0, 0);
        $pdf->Cell(10, 5, '');
        $pdf->Cell(90, 5, self::latin('Diterima oleh kurir'), 0, 1);
        $pdf->Rect(10, $y + 6, 90, 28);
        $pdf->Rect(110, $y + 6, 90, 28);
        $pdf->SetY($y + 36);
        $pdf->Cell(90, 5, 'Nama: ........................................', 0, 0);
        $pdf->Cell(10, 5, '');
        $pdf->Cell(90, 5, 'Nama: ........................................', 0, 1);

        return $pdf->Output('S');
    }

    private static function latin(string $text): string
    {
        $out = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $text);

        return $out === false ? preg_replace('/[^\x20-\x7E]/', '', $text) : $out;
    }

    private static function fit(Fpdi $pdf, string $text, float $width): string
    {
        while ($text !== '' && $pdf->GetStringWidth($text) > $width) {
            $text = mb_substr($text, 0, -2, '8bit').'.';
        }

        return $text;
    }
}
