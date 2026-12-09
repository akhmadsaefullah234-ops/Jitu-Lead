<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\LeadForms\FormFields;
use App\LeadForms\SpamGuard;
use App\Models\PaymentAccount;
use App\Models\Store;
use App\Models\StoreOrder;
use App\Models\TrackingSetting;
use App\Payments\PaymentSettings;
use App\Regions\RegionDirectory;
use App\Shipping\CourierChoice;
use App\Shipping\Regions;
use App\Shipping\Shipping;
use App\Shipping\ShippingQuote;
use App\Store\Affiliates\Referral;
use App\Store\Cart;
use App\Store\CheckoutForm;
use App\Store\Customers\CustomerAddresses;
use App\Store\Customers\CustomerLogin;
use App\Store\Customers\CustomerSession;
use App\Store\PageCache;
use App\Store\PlaceOrder;
use App\Store\StoreSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cart, checkout and the order page of the store (Prompt AA). Never cached; every amount comes from the server.
 */
class CheckoutController extends Controller
{
    public function cart(Request $request): Response
    {
        return PageCache::privateHeaders(response(view('store.cart', ['title' => 'Keranjang', 'tracking' => TrackingSetting::active(), 'pages' => StoreSettings::PAGES])));
    }

    public function checkout(Request $request): Response
    {
        $store = $this->store($request);
        // Prompt AX: a signed-in customer gets the saved addresses (primary first); everyone else the form as before.
        $me = CustomerSession::customer($request);

        return PageCache::privateHeaders(response(view('store.checkout', [
            'me' => $me,
            'saved' => $me ? $me->addresses()->get()->map(fn ($a) => CustomerAddresses::forCheckout($a))->all() : [],
            'accounts' => $me === null && app(CustomerLogin::class)->available(),
            'title' => 'Checkout',
            'tracking' => TrackingSetting::active(),
            'pages' => StoreSettings::PAGES,
            'fields' => CheckoutForm::fields(),
            'address' => CheckoutForm::address(),
            'regions' => CheckoutForm::regionsReady(),
            'payments' => $store->settings()->payments(),
            'codConfirm' => $store->settings()->codNeedsConfirmation(),
            'spam' => SpamGuard::fields(),
            'key' => (string) Str::uuid(),
        ])));
    }

    /** POST /keranjang/hitung: the cart's lines priced by the server. */
    public function price(Request $request): JsonResponse
    {
        $store = $this->store($request);

        return $this->json(Cart::price($request->input('cart'), $store->settings()->lowStock()));
    }

    /** POST /checkout/ongkir: couriers and their prices (after free-shipping rules) for the address picked so far. */
    public function shipping(Request $request): JsonResponse
    {
        $store = $this->store($request);
        $cart = Cart::price($request->input('cart'), $store->settings()->lowStock());

        if ($cart['lines'] === [] || $cart['errors'] !== []) {
            return $this->json(['ok' => false, 'cart' => $cart, 'pesan' => $cart['errors'][0] ?? 'Keranjang kosong.']);
        }

        $field = CheckoutForm::address();
        $raw = array_map(fn ($v) => is_scalar($v) ? mb_substr((string) $v, 0, 100) : '', array_filter((array) $request->input('alamat', []), 'is_scalar'));
        $parts = FormFields::addressValues($field, $raw);
        $city = trim((string) ($parts['kota'] ?? ''));

        if ($city === '') {
            return $this->json(['ok' => false, 'cart' => $cart, 'pesan' => 'Ongkir dihitung setelah kota/kabupaten dipilih.']);
        }

        $province = isset($parts['codes']['provinsi']) ? RegionDirectory::shippingProvince((string) $parts['provinsi'])
            : (Regions::province((string) ($parts['provinsi'] ?? '')) ?? Regions::provinceOfCity($city));

        try {
            $quote = Shipping::quote($store->tenant, $city, $province, Cart::quoteItems($cart['lines']), filled($parts['kecamatan'] ?? null) ? (string) $parts['kecamatan'] : null,
                CourierChoice::ALL, filled($parts['kode_pos'] ?? null) ? (string) $parts['kode_pos'] : null, filled($parts['kelurahan'] ?? null) ? (string) $parts['kelurahan'] : null);
        } catch (Throwable $e) {
            report($e);

            return $this->json(['ok' => false, 'cart' => $cart, 'pesan' => 'Ongkir belum bisa dihitung. Coba lagi sebentar.']);
        }

        if (! $quote->ok() || $quote->options === [] || $quote->subtotal() === null) {
            return $this->json(['ok' => false, 'cart' => $cart, 'pesan' => 'Ongkir ke alamat ini belum bisa dihitung otomatis. Periksa alamatnya, atau pesan lewat WhatsApp.']);
        }

        $subtotal = (int) $quote->subtotal();
        $primary = $quote->primaryCourier;
        // Prompt AY: the buyer's discount of an affiliate link (checked again when the order is placed).
        $discount = min(Referral::previewDiscount($request, $cart['lines']), $subtotal);

        return $this->json(['ok' => true, 'cart' => $cart, 'subtotal' => $subtotal, 'subtotal_text' => ShippingQuote::rupiah($subtotal),
            'potongan' => $discount, 'potongan_text' => $discount > 0 ? '-'.ShippingQuote::rupiah($discount) : null, 'options' => array_map(fn ($o) => [
                'kurir' => $o->courier,
                'ongkir' => $o->price,
                'ongkir_text' => $o->price === 0 ? 'Gratis' : ShippingQuote::rupiah($o->price),
                'normal_text' => $o->discount() > 0 ? ShippingQuote::rupiah((int) $o->normalPrice) : null,
                'promo' => $o->discount() > 0 ? $o->promo : null,
                'total' => $subtotal + $o->price - $discount,
                'total_text' => ShippingQuote::rupiah($subtotal + $o->price - $discount),
                'utama' => $primary !== null && mb_strtolower($primary) === mb_strtolower($o->courier),
            ], $quote->options)]);
    }

    /** POST /checkout: the order. JSON for the checkout page's script, a plain page otherwise. */
    public function place(Request $request, PlaceOrder $place): JsonResponse|Response
    {
        App::setLocale('id');
        $result = $place($this->store($request), $request);

        if (! $result['ok']) {
            return $this->json(['ok' => false, 'errors' => $result['errors'] ?? []], 422);
        }

        // Prompt AX: the signed-in customer who ordered with their own number is linked to the buyer's lead.
        $me = CustomerSession::customer($request);
        $order = $result['order'];

        if ($me !== null && $me->lead_id === null && $order->lead_id !== null && hash_equals((string) $me->phone_hash, (string) $order->phone_hash)) {
            $me->forceFill(['lead_id' => $order->lead_id])->save();
        }

        return $this->json(['ok' => true, 'url' => '/pesanan/'.$order->token, 'duplicate' => $result['duplicate'] ?? false]);
    }

    /**
     * The buyer's own order page, by the unguessable token the checkout answered with. It shows what the buyer just
     * ordered and how to pay; never the address or the number, and nothing after 3 days.
     */
    public function order(Request $request, string $token): Response
    {
        $store = $this->store($request);
        $order = StoreOrder::query()->where('token', $token)->where('created_at', '>=', now()->subDays(3))->first();
        abort_if($order === null, 404);
        $accounts = $order->payment_type === 'transfer' ? PaymentSettings::of($store->tenant)->accounts()->map(fn (PaymentAccount $a) => [
            'bank' => $a->bank_name, 'number' => $a->account_number, 'holder' => $a->account_holder,
        ])->all() : [];

        return PageCache::privateHeaders(response(view('store.order', [
            'title' => 'Pesanan '.$order->number, 'order' => $order, 'accounts' => $accounts, 'tracking' => TrackingSetting::active(), 'pages' => StoreSettings::PAGES,
            'signedIn' => CustomerSession::customer($request) !== null, 'canSignIn' => app(CustomerLogin::class)->available(),
            'waText' => $order->status === StoreOrder::COD_CHECK ? 'OK, pesanan COD '.$order->number.' sudah sesuai.' : 'Halo, saya sudah pesan '.$order->number.'.',
        ])));
    }

    private function store(Request $request): Store
    {
        return $request->attributes->get('store');
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return PageCache::privateHeaders(response()->json($data, $status));
    }
}
