<?php

namespace App\Store\Affiliates;

use App\Models\Affiliate;
use App\Models\AffiliateClick;
use App\Models\AffiliateCommission;
use App\Models\AffiliateProgram;
use App\Models\StoreCustomerAddress;
use App\Models\StoreOrder;
use App\Store\Customers\CustomerSession;
use App\Store\OrderGuard;
use Illuminate\Http\Request;

/**
 * Which affiliate a checkout counts for (Prompt AY), worked out on the server from the attribution cookie only (the
 * ?ref= the old checkout sent is kept on the order as before, never trusted).
 *
 * Self-referral is refused: the buyer's number, address or device is the affiliate's own (the number the affiliate
 * proved, the addresses saved in the affiliate's account or used in the affiliate's own orders, a browser signed in
 * as the affiliate, or a device the affiliate opened the dashboard with). Such an order gets no discount and its
 * commission line is recorded as void, so the owner sees the attempt.
 */
final class Referral
{
    /**
     * @param  list<array{product_id: int, quantity: int}>  $lines  the priced cart lines
     * @return ?array{affiliate: Affiliate, click: AffiliateClick, self: ?string, discount: int, amount: int, packages: int, rules: array}
     */
    public static function resolve(Request $request, string $phone, array $parts, string $address, array $lines): ?array
    {
        $program = AffiliateProgram::live();
        $click = $program === null ? null : AffiliateLinks::click($request);

        if ($click === null) {
            return null;
        }

        $settings = $program->settings();
        $affiliate = $click->affiliate;
        $amount = 0;
        $packages = 0;

        foreach ($lines as $line) {
            $each = $settings->commissionFor((int) $line['product_id']);

            if ($each > 0) {
                $amount += $each * (int) $line['quantity'];
                $packages += (int) $line['quantity'];
            }
        }

        $self = self::selfReferral($request, $affiliate, $phone, $parts, $address);

        return [
            'affiliate' => $affiliate, 'click' => $click, 'self' => $self,
            // Only an order with a package of the programme gets the buyer's discount.
            'discount' => $self === null && $packages > 0 ? $settings->buyerDiscount() : 0,
            'amount' => $amount, 'packages' => $packages, 'rules' => $settings->snapshot(),
        ];
    }

    /** The discount the checkout shows before the buyer's number is known (the order checks self-referral again). */
    public static function previewDiscount(Request $request, array $lines): int
    {
        $program = AffiliateProgram::live();

        if ($program === null || AffiliateLinks::click($request) === null) {
            return 0;
        }

        foreach ($lines as $line) {
            if ($program->settings()->commissionFor((int) $line['product_id']) > 0) {
                return $program->settings()->buyerDiscount();
            }
        }

        return 0;
    }

    /** The order's commission line, written in the same transaction as the order. */
    public static function record(StoreOrder $order, array $referral): ?AffiliateCommission
    {
        if ($referral['packages'] === 0) {
            return null;
        }

        return AffiliateCommission::query()->create([
            'affiliate_id' => $referral['affiliate']->getKey(), 'store_order_id' => $order->getKey(), 'type' => AffiliateCommission::ORDER,
            'status' => $referral['self'] !== null ? AffiliateCommission::VOID : AffiliateCommission::PENDING,
            'amount' => $referral['amount'], 'packages' => $referral['packages'], 'rules' => $referral['rules'],
            'void_reason' => $referral['self'] !== null ? 'Rujuk diri sendiri: '.$referral['self'] : null,
        ]);
    }

    /** @return ?string why this checkout is the affiliate's own, or null */
    public static function selfReferral(Request $request, Affiliate $affiliate, string $phone, array $parts, string $address): ?string
    {
        if (hash_equals((string) $affiliate->phone_hash, OrderGuard::hash($phone))) {
            return 'nomor sama';
        }

        $me = CustomerSession::customer($request);

        if ($me !== null && hash_equals((string) $affiliate->phone_hash, (string) $me->phone_hash)) {
            return 'masuk sebagai afiliasi';
        }

        if (in_array(AffiliateLinks::device($request), (array) $affiliate->device_hashes, true)) {
            return 'perangkat sama';
        }

        $mine = self::place((string) ($parts['street'] ?? $address), (string) ($parts['kota'] ?? ''));

        if ($mine !== null && in_array($mine, self::affiliatePlaces($affiliate), true)) {
            return 'alamat sama';
        }

        return null;
    }

    /** @return list<string> the affiliate's own addresses, compared loosely (letters and digits of street + city) */
    private static function affiliatePlaces(Affiliate $affiliate): array
    {
        $places = [];

        if ($affiliate->store_customer_id !== null) {
            foreach (StoreCustomerAddress::query()->where('store_customer_id', $affiliate->store_customer_id)->get(['parts']) as $saved) {
                $places[] = self::place((string) ($saved->parts['street'] ?? ''), (string) ($saved->parts['kota'] ?? ''));
            }
        }

        // The address on the lead of the affiliate's own store orders.
        foreach (StoreOrder::query()->with('lead:id,shipping_address_parts')->where('phone_hash', $affiliate->phone_hash)->latest('id')->limit(20)->get(['id', 'lead_id']) as $order) {
            $parts = (array) ($order->lead?->shipping_address_parts ?? []);
            $places[] = self::place((string) ($parts['street'] ?? ''), (string) ($parts['kota'] ?? ''));
        }

        return array_values(array_filter($places));
    }

    private static function place(string $street, string $city): ?string
    {
        $street = preg_replace('/[^a-z0-9]/', '', mb_strtolower($street));
        $city = preg_replace('/[^a-z0-9]/', '', str_replace(['kabupaten', 'kota', 'kab.'], '', mb_strtolower($city)));

        return mb_strlen((string) $street) >= 6 ? $street.'|'.$city : null;
    }
}
