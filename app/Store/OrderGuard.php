<?php

namespace App\Store;

use App\Models\Lead;
use App\Models\Shipment;
use App\Models\Store;
use App\Models\StoreOrder;
use App\Shipping\Carriers\ShipmentStatus;
use App\Shipping\ShippingQuote;

/**
 * What keeps the checkout from being abused (Prompt AA), on top of the rate limits of the routes and the robot
 * trap of App\LeadForms\SpamGuard:
 * - orders per WhatsApp number and per visitor (IP) per day, counted per store, kept as hashes only;
 * - COD: one waiting (unconfirmed) COD order per number, an optional highest COD total, and no COD for a number
 *   whose earlier COD parcel came back (returned) until CS clears it by taking an order by hand;
 * - COD orders wait for the buyer's OK on WhatsApp before they are packed (App\Store\CodConfirmation).
 */
final class OrderGuard
{
    public static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    /** @return ?string why the order is refused, as told to the buyer */
    public static function refuse(Store $store, string $phone, string $ip, string $payment, int $total): ?string
    {
        $limits = (array) config('store.limits');
        $since = now()->subDay();
        $orders = StoreOrder::query()->where('created_at', '>=', $since)->where('status', '!=', StoreOrder::CANCELLED);

        if ((clone $orders)->where('phone_hash', self::hash($phone))->count() >= (int) ($limits['orders_per_phone_per_day'] ?? 3)) {
            return 'Nomor WhatsApp ini sudah membuat beberapa pesanan hari ini. Hubungi kami lewat WhatsApp untuk pesanan berikutnya.';
        }

        if ((clone $orders)->where('ip_hash', self::hash($ip))->count() >= (int) ($limits['orders_per_ip_per_day'] ?? 6)) {
            return 'Terlalu banyak pesanan dari perangkat ini hari ini. Hubungi kami lewat WhatsApp.';
        }

        if ($payment !== 'cod') {
            return null;
        }

        if (($max = $store->settings()->codMaxTotal()) !== null && $total > $max) {
            return 'COD hanya untuk total sampai '.ShippingQuote::rupiah($max).'. Pilih transfer, atau hubungi kami lewat WhatsApp.';
        }

        $waiting = StoreOrder::query()->where('phone_hash', self::hash($phone))->where('status', StoreOrder::COD_CHECK)
            ->where('created_at', '>=', now()->subDays(CodConfirmation::WAITS_DAYS))->count();

        if ($waiting >= (int) ($limits['open_cod_per_phone'] ?? 1)) {
            return 'Masih ada pesanan COD Anda yang menunggu konfirmasi di WhatsApp. Balas OK di WhatsApp dulu, atau pilih transfer.';
        }

        $lead = Lead::query()->where('phone', $phone)->latest('id')->first();

        $returned = $lead === null ? null : Shipment::query()->where('lead_id', $lead->getKey())->where('is_cod', true)->where('status', ShipmentStatus::RETURNED)->max('created_at');

        if ($returned !== null && ! Shipment::query()->where('lead_id', $lead->getKey())->where('status', ShipmentStatus::DELIVERED)->where('created_at', '>', $returned)->exists()) {
            return 'COD belum bisa dipakai untuk nomor ini. Silakan pilih transfer, atau hubungi kami lewat WhatsApp.';
        }

        return null;
    }
}
