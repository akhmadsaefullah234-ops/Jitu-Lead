<?php

namespace App\Shipping\Shipments;

use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Filament\Support\PaymentReceivedAction;
use App\Filament\Support\ShipmentActions;
use App\Models\Lead;
use App\Support\Period;

/**
 * "Perlu ditindak" (Dasbor, Prompt BB; no longer on the Pengiriman page since Prompt BC): what waits for someone, with how many, each row a link
 * to the list already filtered. Each count is a status card of the Pengiriman page (Shipment::scopeTab), so the
 * numbers match the cards when the period there is "Semua tanggal". Every date counts (no period), rows of 0 are left out. Counts follow the viewer's
 * access: ShipmentResource and LeadResource limit an agent to their own leads.
 */
final class ShippingTasks
{
    /** How many waiting transfer proofs the row lists with their own button; the rest are behind the link. */
    public const PROOF_LEADS = 5;

    /**
     * @return list<array{key: string, label: string, count: int, url: string, tone: string, leads?: list<array{id: int, name: string, url: string}>}>
     */
    public static function rows(): array
    {
        $rows = [];

        if (ShipmentActions::available()) {
            $parcels = fn (string $tab) => ShipmentResource::getEloquentQuery()->tab($tab);
            $link = fn (array $query) => ShipmentResource::getUrl('index', $query + ['periode' => Period::ALL]);

            $rows[] = ['key' => 'pickup_failed', 'label' => 'Gagal dijemput', 'count' => $parcels('pickup_failed')->count(),
                'url' => $link(['tab' => 'pickup_failed']), 'tone' => 'danger'];
            $rows[] = ['key' => 'delivery_failed', 'label' => 'Gagal antar, belum dihubungi CS', 'count' => $parcels('delivery_failed')->whereNull('cs_outcome')->count(),
                'url' => $link(['tab' => 'delivery_failed', 'kendala' => 'butuh']), 'tone' => 'danger'];
            $rows[] = ['key' => 'returning', 'label' => 'Retur dalam perjalanan', 'count' => $parcels('returning')->count(),
                'url' => $link(['tab' => 'returning']), 'tone' => 'warning'];
            $rows[] = ['key' => 'unprinted', 'label' => 'Label belum dicetak', 'count' => $parcels('unprinted')->count(),
                'url' => $link(['tab' => 'unprinted']), 'tone' => 'warning'];
            $rows[] = ['key' => 'action', 'label' => 'Perlu tindakan', 'count' => $parcels('action')->count(),
                'url' => $link(['tab' => 'action']), 'tone' => 'danger'];
        }

        $proofs = fn () => LeadResource::getEloquentQuery()->whereNotNull('payment_proof_at')->whereNull('paid_at');
        $rows[] = ['key' => 'payment_proof', 'label' => 'Bukti transfer menunggu dicek',
            'count' => $proofs()->count(),
            'url' => LeadResource::getUrl('index', ['filters' => ['bukti' => ['isActive' => true]]]), 'tone' => 'info',
            // Prompt BC: the oldest few, each with "Pembayaran diterima" right in the row (PaymentReceivedAction).
            'leads' => $proofs()->with('stage')->orderBy('payment_proof_at')->limit(self::PROOF_LEADS)->get()
                ->filter(fn (Lead $lead) => PaymentReceivedAction::shows($lead))
                ->map(fn (Lead $lead) => ['id' => $lead->getKey(), 'name' => $lead->name, 'url' => LeadResource::getUrl('edit', ['record' => $lead])])->values()->all()];

        return array_values(array_filter($rows, fn (array $row) => $row['count'] > 0));
    }

    /**
     * The red number of the Pengiriman menu: the "Gagal dijemput" card plus the "Gagal antar" parcels CS has not
     * contacted yet ("Belum dihubungi CS"), the same definitions as the cards.
     */
    public static function problems(): int
    {
        return ShipmentResource::getEloquentQuery()->tab('pickup_failed')->count()
            + ShipmentResource::getEloquentQuery()->tab('delivery_failed')->whereNull('cs_outcome')->count();
    }
}
