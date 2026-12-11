<?php

namespace App\Shipping\Shipments;

use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Filament\Support\ShipmentActions;
use App\Support\Period;

/**
 * "Perlu ditindak" (Pengiriman page and Dasbor, Prompt BB): what waits for someone, with how many, each row a link
 * to the list already filtered. Every date counts (no period), rows of 0 are left out. Counts follow the viewer's
 * access: ShipmentResource and LeadResource limit an agent to their own leads.
 */
final class ShippingTasks
{
    /**
     * @return list<array{key: string, label: string, count: int, url: string, tone: string}>
     */
    public static function rows(): array
    {
        $rows = [];

        if (ShipmentActions::available()) {
            $parcels = fn (string $tab) => ShipmentResource::getEloquentQuery()->tab($tab);
            $link = fn (array $query) => ShipmentResource::getUrl('index', $query + ['periode' => Period::ALL]);

            $rows[] = ['key' => 'pickup_failed', 'label' => 'Gagal dijemput', 'count' => $parcels('pickup_failed')->count(),
                'url' => $link(['tab' => 'pickup_failed']), 'tone' => 'danger'];
            $rows[] = ['key' => 'delivery_failed', 'label' => 'Gagal antar, belum ditindaklanjuti', 'count' => $parcels('delivery_failed')->whereNull('cs_outcome')->count(),
                'url' => $link(['tab' => 'delivery_failed', 'kendala' => 'butuh']), 'tone' => 'danger'];
            $rows[] = ['key' => 'returning', 'label' => 'Retur dalam perjalanan ke gudang', 'count' => $parcels('returning')->count(),
                'url' => $link(['tab' => 'returning']), 'tone' => 'warning'];
            $rows[] = ['key' => 'unprinted', 'label' => 'Label belum dicetak', 'count' => $parcels('unprinted')->count(),
                'url' => $link(['tab' => 'unprinted']), 'tone' => 'warning'];
        }

        $rows[] = ['key' => 'payment_proof', 'label' => 'Bukti transfer menunggu dicek',
            'count' => LeadResource::getEloquentQuery()->whereNotNull('payment_proof_at')->whereNull('paid_at')->count(),
            'url' => LeadResource::getUrl('index', ['filters' => ['bukti' => ['isActive' => true]]]), 'tone' => 'info'];

        return array_values(array_filter($rows, fn (array $row) => $row['count'] > 0));
    }

    /** The red number of the Pengiriman menu: parcels with a problem nobody has handled yet. */
    public static function problems(): int
    {
        return ShipmentResource::getEloquentQuery()->tab('pickup_failed')->count()
            + ShipmentResource::getEloquentQuery()->tab('delivery_failed')->whereNull('cs_outcome')->count();
    }
}
