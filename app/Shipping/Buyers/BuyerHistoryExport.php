<?php

namespace App\Shipping\Buyers;

use App\Models\Shipment;
use App\Shipping\Carriers\ShipmentStatus;
use Illuminate\Support\Collection;

/**
 * "Unduh Excel" of Riwayat Pembeli (Prompt W): one .xlsx with the sheets Semua, Sukses, Retur, Gagal-Proses, Belum
 * dikirim and Ringkasan (return rate by kecamatan, courier, product, way of paying and ad). Only the rows given (the
 * current agency's), formula-safe (SafeSheet), written to a temporary file the caller sends and deletes.
 */
final class BuyerHistoryExport
{
    public const HEADER = ['Nama', 'No. HP', 'Kelompok', 'Riwayat kirim', 'Alasan penilaian', 'Jumlah paket', 'Diterima', 'Retur', 'Gagal antar', 'Nilai diterima (Rp)',
        'Alamat', 'Kecamatan', 'Kota', 'Kurir', 'Alasan retur', 'Tanggal terakhir'];

    public const SHEETS = [
        'Semua' => null,
        'Sukses' => BuyerHistory::SUCCESS,
        'Retur' => BuyerHistory::RETURNED,
        'Gagal-Proses' => BuyerHistory::PROCESS,
        'Belum dikirim' => BuyerHistory::NOT_SENT,
    ];

    /**
     * @param  Collection<int, BuyerRow>  $rows
     * @param  array<int, RiskAssessment>  $risks  by latest lead id
     */
    public function write(Collection $rows, array $risks = []): string
    {
        $sheet = new SafeSheet;
        $tz = BuyerHistory::tz();

        foreach (self::SHEETS as $name => $group) {
            $sheet->sheet($name, self::HEADER);

            foreach ($rows->when($group !== null, fn ($c) => $c->where('group', $group)) as $row) {
                $risk = $risks[$row->latestLead->getKey()] ?? null;
                $sheet->row([
                    $row->name, $row->phone, $row->groupLabel(), $risk?->label() ?? '', $risk ? str_replace("\n", '; ', $risk->details()) : '',
                    $row->parcels, $row->delivered, $row->returned, $row->failedAttempts, $row->deliveredValue,
                    $row->address, $row->kecamatan, $row->kota, $row->courier, implode('; ', $row->returnReasons), $row->lastAt?->timezone($tz)->format('Y-m-d'),
                ]);
            }
        }

        $sheet->sheet('Ringkasan', ['Menurut', 'Nilai', 'Paket selesai', 'Diterima', 'Retur', 'Tingkat retur (%)']);

        foreach (self::summary($rows) as $line) {
            $sheet->row($line);
        }

        return $sheet->close();
    }

    /**
     * Return rate of finished parcels (delivered, coming back or back) by kecamatan, courier, product, way of paying
     * and ad, the most parcels first.
     *
     * @param  Collection<int, BuyerRow>  $rows
     * @return list<array{0: string, 1: string, 2: int, 3: int, 4: int, 5: float}>
     */
    public static function summary(Collection $rows): array
    {
        $parcels = $rows->flatMap(fn (BuyerRow $r) => $r->shipments)
            ->filter(fn (Shipment $s) => in_array($s->status, [ShipmentStatus::DELIVERED, ...BuyerHistory::RETURN_STATUSES], true));

        $dimensions = [
            'Kecamatan' => fn (Shipment $s) => trim(implode(', ', array_filter([data_get($s->lead?->shipping_address_parts, 'kecamatan'), data_get($s->lead?->shipping_address_parts, 'kota')]))) ?: '(tanpa kecamatan)',
            'Kurir' => fn (Shipment $s) => $s->courier ?: '(tanpa kurir)',
            'Produk' => fn (Shipment $s) => $s->lead?->property?->name ?: '(tanpa produk)',
            'Cara bayar' => fn (Shipment $s) => $s->is_cod ? 'COD' : 'Transfer',
            'Iklan' => fn (Shipment $s) => $s->lead?->ad_title ?: ($s->lead?->ad_id ? 'ID '.$s->lead->ad_id : '(tanpa iklan)'),
        ];

        $out = [];

        foreach ($dimensions as $label => $by) {
            foreach ($parcels->groupBy($by)->sortByDesc(fn ($g) => $g->count()) as $value => $group) {
                $returned = $group->filter(fn (Shipment $s) => in_array($s->status, BuyerHistory::RETURN_STATUSES, true))->count();
                $out[] = [$label, (string) $value, $group->count(), $group->count() - $returned, $returned, round($returned / max(1, $group->count()) * 100, 1)];
            }
        }

        return $out;
    }
}
