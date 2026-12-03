<?php

namespace App\Shipping\Shipments;

use App\Models\ParcelFollowUp;
use App\Models\Shipment;
use App\Models\User;
use App\Shipping\Carriers\ShipmentStatus;
use App\Support\CurrentTenant;
use Illuminate\Support\Collection;

/**
 * Pengiriman > "Gagal dikirim" (Prompt V): parcels the courier could not deliver (delivery_failed) or is bringing
 * back (returning), oldest failure first. Everything here only reads or writes our own records: nothing messages the
 * buyer, and no provider endpoint is called (Everpro has no documented redelivery call; CS asks the courier).
 *
 * "Catat tindak lanjut" keeps CS's last word on the parcel (shipments.cs_*), a note on the lead, and the structured
 * cause of the failure (shipments.return_cause: buyer, courier, address, other) that the buyer history reads.
 */
final class DeliveryFailures
{
    /** The automatic follow-up (ParcelFollowUps) of a parcel, in a few words. */
    public static function followUpStatus(Shipment $shipment): string
    {
        /** @var ParcelFollowUp|null $row */
        $row = $shipment->relationLoaded('parcelFollowUp') ? $shipment->parcelFollowUp : $shipment->parcelFollowUp()->first();

        if ($row === null) {
            return ParcelFollowUpSettings::of(app(CurrentTenant::class)->get())->enabled ? 'Belum mulai' : 'Mati';
        }

        if ($row->state === ParcelFollowUp::STOPPED) {
            return 'Berhenti: '.($row->stop_reason ?: 'dihentikan').($row->sent_count > 0 ? ' ('.$row->sent_count.' pesan)' : '');
        }

        return 'Aktif · '.$row->sent_count.' pesan terkirim';
    }

    /** "Antar ulang diminta · Kesalahan pembeli: pembeli minta antar Senin" (CS's last note, with the cause). */
    public static function lastNote(Shipment $shipment): ?string
    {
        $parts = array_filter([
            Shipment::CS_OUTCOMES[$shipment->cs_outcome] ?? null,
            Shipment::RETURN_CAUSES[$shipment->return_cause] ?? null,
        ]);

        $head = implode(' · ', $parts);
        $note = trim((string) $shipment->cs_note);

        return $head === '' && $note === '' ? null : trim($head.($note !== '' ? ($head !== '' ? ': ' : '').$note : ''));
    }

    /**
     * "Catat tindak lanjut": what CS did, the cause (suggested from the outcome when left empty) and a note. Only our
     * records change; a note is written on the lead.
     *
     * @param  array{outcome?: ?string, cause?: ?string, note?: ?string}  $data
     */
    public static function record(Shipment $shipment, array $data, ?User $user): void
    {
        $outcome = array_key_exists($data['outcome'] ?? '', Shipment::CS_OUTCOMES) ? $data['outcome'] : null;
        $cause = array_key_exists($data['cause'] ?? '', Shipment::RETURN_CAUSES) ? $data['cause'] : (Shipment::OUTCOME_CAUSE[$outcome] ?? null);
        $note = filled($data['note'] ?? null) ? mb_substr(trim((string) $data['note']), 0, 1000) : null;

        $shipment->forceFill([
            'cs_outcome' => $outcome, 'cs_note' => $note, 'cs_noted_at' => now(), 'cs_noted_by' => $user?->getKey(),
        ] + ($cause !== null && $cause !== $shipment->return_cause
            ? ['return_cause' => $cause, 'return_cause_at' => now(), 'return_cause_by' => $user?->getKey()]
            : []))->save();

        $shipment->lead?->activities()->create([
            'user_id' => $user?->getKey(), 'type' => 'delivery_follow_up',
            'body' => 'Tindak lanjut paket '.($shipment->awb ?: '#'.$shipment->getKey()).': '.(self::lastNote($shipment) ?? '-'),
            'meta' => ['shipment_id' => $shipment->getKey(), 'outcome' => $outcome, 'cause' => $shipment->return_cause, 'note' => $note],
        ]);
    }

    /**
     * "Salin data untuk kurir": what the courier needs to try again, for one or more parcels. Unlike the failed
     * pickup list it carries the phone and address, because the courier must reach the buyer.
     *
     * @param  iterable<Shipment>  $shipments
     */
    public static function courierText(iterable $shipments, string $tz): string
    {
        return collect($shipments)->map(function (Shipment $s) use ($tz) {
            $lead = $s->lead;
            $address = trim(implode(', ', array_filter([$lead?->shipping_address, data_get($lead?->shipping_address_parts, 'kecamatan'), data_get($lead?->shipping_address_parts, 'kota')])));

            return implode("\n", array_filter([
                'Resi: '.($s->awb ?: '-').' ('.($s->courier ?: 'kurir').')',
                'Penerima: '.($lead?->name ?: '-'),
                'No. HP: '.($lead?->phone ?: '-'),
                'Alamat: '.($address !== '' ? $address : '-'),
                $s->is_cod ? 'COD: Rp'.number_format((int) $s->cod_amount, 0, ',', '.') : null,
                'Gagal antar sejak: '.($s->delivery_failed_at?->timezone($tz)->translatedFormat('d M Y') ?? '-').' ('.$s->deliveryAttempts().'x percobaan)',
                ($r = $s->deliveryFailedReason()) ? 'Alasan kurir: '.$r : null,
                ($n = self::lastNote($s)) ? 'Tindak lanjut: '.$n : null,
            ]));
        })->implode("\n\n");
    }

    /** @return array{text: string, count: int, label: string, empty: string} for the copy view */
    public static function courierData(Collection $shipments, string $tz): array
    {
        return ['text' => self::courierText($shipments, $tz), 'count' => $shipments->count(), 'label' => 'Data paket gagal dikirim', 'empty' => 'Tidak ada paket yang gagal dikirim.'];
    }

    /** True while the parcel is in the "Gagal dikirim" tab. */
    public static function inTab(Shipment $shipment): bool
    {
        return $shipment->state === Shipment::SHIPPED && $shipment->final_at === null && in_array($shipment->status, Shipment::DELIVERY_FAILED_TAB, true);
    }

    /** Catat tindak lanjut is offered on a parcel that failed, is coming back, or came back. */
    public static function notable(Shipment $shipment): bool
    {
        return in_array($shipment->status, [ShipmentStatus::DELIVERY_FAILED, ShipmentStatus::RETURNING, ShipmentStatus::RETURNED], true);
    }
}
