<?php

namespace App\Store\Customers;

use App\Models\Shipment;
use App\Models\StoreCustomer;
use App\Models\StoreOrder;
use App\Shipping\Carriers\ShipmentStatus;

/**
 * "Pesanan saya" of a signed-in store customer (Prompt AX): the store orders typed with the number the customer proved
 * by a code, never any other. Status and resi are read from the CRM: the order's status, the lead's payment, and the
 * first shipment of the lead made after the order (and before the lead's next store order). Read only.
 */
final class CustomerOrders
{
    public const LIMIT = 50;

    /** @return list<array{order: StoreOrder, status: string, tone: string, awb: ?string, courier: ?string}> */
    public static function of(StoreCustomer $customer): array
    {
        $orders = $customer->orders()->with('lead')->latest('id')->limit(self::LIMIT)->get();

        return $orders->map(function (StoreOrder $order) use ($orders) {
            $next = $orders->filter(fn (StoreOrder $o) => $o->lead_id === $order->lead_id && $o->id > $order->id)->sortBy('id')->first();
            $shipment = $order->status === StoreOrder::RECORDED && $order->lead_id !== null
                ? Shipment::query()->where('lead_id', $order->lead_id)->where('created_at', '>=', $order->created_at)
                    ->when($next, fn ($q) => $q->where('created_at', '<', $next->created_at))
                    ->where('state', '!=', Shipment::CANCELLED)->orderBy('id')->first()
                : null;
            [$status, $tone] = self::status($order, $shipment);

            return ['order' => $order, 'status' => $status, 'tone' => $tone, 'awb' => $shipment?->awb, 'courier' => $shipment?->courier ?? $order->courier];
        })->all();
    }

    /** @return array{0: string, 1: string} the words for the buyer and a tone (ok, wait, bad) */
    private static function status(StoreOrder $order, ?Shipment $shipment): array
    {
        return match (true) {
            $order->status === StoreOrder::CANCELLED => ['Dibatalkan', 'bad'],
            $order->status === StoreOrder::COD_CHECK => ['Menunggu konfirmasi COD di WhatsApp', 'wait'],
            $order->status === StoreOrder::REVIEW => ['Sedang dicek admin', 'wait'],
            $shipment !== null && filled($shipment->status) => [ShipmentStatus::label($shipment->status), $shipment->status === ShipmentStatus::DELIVERED ? 'ok' : (in_array($shipment->status, ShipmentStatus::ACTION, true) ? 'bad' : 'wait')],
            $shipment !== null && filled($shipment->awb) => ['Resi dibuat', 'wait'],
            $order->payment_type === 'transfer' && ($order->lead?->paid_at === null || $order->lead->paid_at->lt($order->created_at)) => ['Menunggu pembayaran', 'wait'],
            default => ['Diproses', 'wait'],
        };
    }
}
