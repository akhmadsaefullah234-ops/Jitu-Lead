<?php

namespace App\Store;

use App\Actions\MoveLeadToStage;
use App\Actions\RecordOrder;
use App\Actions\RegisterLead;
use App\Ai\ClosedOrder;
use App\Automation\RetailStages;
use App\Enums\Role;
use App\LeadForms\FormFields;
use App\LeadForms\SpamGuard;
use App\Leads\AddressCheck;
use App\Models\Lead;
use App\Models\Store;
use App\Models\StoreOrder;
use App\Models\User;
use App\Push\Alerts;
use App\Regions\RegionDirectory;
use App\Shipping\Regions;
use App\Shipping\Shipping;
use App\Shipping\ShippingQuote;
use App\Store\Affiliates\Referral;
use App\Support\PhoneNumber;
use App\Tracking\PipelineConversions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * One checkout of the online store (Prompt AA). Nothing the browser sends about money is read: the lines are priced
 * from the catalogue (App\Store\Cart), the shipping cost comes from Shipping::quote with the product's free-shipping
 * rules, the total is added up here, and RecordOrder prices it all again as it always does.
 *
 * - The buyer is the lead with that WhatsApp number (App\Actions\RegisterLead), source "Toko", UTM tags kept.
 * - The order is written the way the chat writes it (App\Actions\RecordOrder): stages, payment instructions with the
 *   unique code, resi. One order is one order_recorded, so one Purchase (App\Tracking\PipelineConversions).
 * - An order already recorded and not yet sent is never overwritten (App\Ai\ClosedOrder): the same order twice is
 *   shown again, a different one goes to CS ("Perlu dicek CS"). A buyer whose order was sent or finished orders again.
 * - Stock is taken atomically before the CRM is touched (App\Store\Stock); out of stock refuses the order.
 * - COD waits for the buyer's OK on WhatsApp (App\Store\CodConfirmation) unless the agency turned that off.
 *
 * Runs inside the store's tenant.
 */
final class PlaceOrder
{
    public function __construct(private RegisterLead $register, private RecordOrder $record, private Stock $stock, private CodConfirmation $cod, private MoveLeadToStage $move) {}

    /**
     * @return array{ok: bool, errors?: array<string, list<string>>, order?: StoreOrder, duplicate?: bool}
     */
    public function __invoke(Store $store, Request $request): array
    {
        $settings = $store->settings();
        $tenant = $store->tenant;
        $key = (string) $request->input('k', '');

        if (preg_match('/^[A-Za-z0-9-]{16,64}$/', $key) !== 1) {
            return $this->fail('form', 'Muat ulang halaman checkout lalu coba lagi.');
        }

        // The same checkout sent twice (a double tap, a retry): the first order is shown again.
        if (($done = StoreOrder::query()->where('idempotency_key', $key)->first()) !== null) {
            return ['ok' => true, 'order' => $done, 'duplicate' => true];
        }

        $fields = CheckoutForm::fields();
        $input = FormFields::prepare($fields, (array) $request->input('f', []));
        $validator = Validator::make(['f' => $input] + $request->only(['bayar', 'kurir', 'ref', 'event_id', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'fbp', 'fbc']), [
            ...FormFields::rules($fields),
            'bayar' => ['required', 'in:'.implode(',', $settings->payments())],
            'kurir' => ['nullable', 'string', 'max:80'],
            // ?ref= the page sent: kept on the order as before; the affiliate counted comes from the cookie (Prompt AY).
            'ref' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'event_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'utm_source' => ['nullable', 'string', 'max:200'], 'utm_medium' => ['nullable', 'string', 'max:200'], 'utm_campaign' => ['nullable', 'string', 'max:200'],
            'utm_content' => ['nullable', 'string', 'max:200'], 'utm_term' => ['nullable', 'string', 'max:200'],
            'fbp' => ['nullable', 'string', 'max:200'], 'fbc' => ['nullable', 'string', 'max:500'],
        ], ['bayar.required' => 'Pilih cara bayar.', 'bayar.in' => 'Cara bayar ini tidak tersedia.'], FormFields::attributes($fields) + ['bayar' => 'cara bayar', 'kurir' => 'kurir']);

        if ($validator->fails()) {
            return ['ok' => false, 'errors' => $validator->errors()->toArray()];
        }

        $data = $validator->validated();
        $answers = FormFields::answers($fields, $data['f']);
        $phone = PhoneNumber::whatsapp($answers['lead']['phone'] ?? null);

        if ($phone === null) {
            return $this->fail('f.whatsapp', 'Nomor WhatsApp tidak valid.');
        }

        $phone = PhoneNumber::normalize($phone);
        $parts = (array) ($answers['lead']['shipping_address_parts'] ?? []);
        $address = (string) ($answers['lead']['shipping_address'] ?? '');

        if (($problem = AddressCheck::problem($parts, $address)) !== null) {
            return $this->fail('f.alamat', $problem);
        }

        // The robot trap and the signed page time of App\LeadForms\SpamGuard; the checkout always has both.
        $spam = SpamGuard::check($request, $phone);
        $seconds = SpamGuard::secondsSinceLoad($request);

        if ($spam['verdict'] === SpamGuard::REJECT || $seconds === null || $seconds < SpamGuard::MIN_SECONDS) {
            SpamGuard::reject($request, $tenant->getKey(), null, 'store', $spam['reasons'] ?: ['Waktu halaman checkout tidak valid']);

            return $this->fail('form', 'Pesanan belum bisa dikirim. Muat ulang halaman lalu coba lagi.');
        }

        $cart = Cart::price($request->input('cart'), $settings->lowStock());

        if ($cart['lines'] === []) {
            return $this->fail('cart', 'Keranjang kosong.');
        }

        if ($cart['errors'] !== []) {
            return ['ok' => false, 'errors' => ['cart' => $cart['errors']]];
        }

        $city = trim((string) ($parts['kota'] ?? ''));
        $province = isset($parts['codes']['provinsi']) ? RegionDirectory::shippingProvince((string) $parts['provinsi'])
            : (Regions::province((string) ($parts['provinsi'] ?? '')) ?? Regions::provinceOfCity($city));
        $quote = Shipping::quote($tenant, $city, $province, Cart::quoteItems($cart['lines']), filled($parts['kecamatan'] ?? null) ? (string) $parts['kecamatan'] : null,
            filled($data['kurir'] ?? null) ? (string) $data['kurir'] : null, filled($parts['kode_pos'] ?? null) ? (string) $parts['kode_pos'] : null,
            filled($parts['kelurahan'] ?? null) ? (string) $parts['kelurahan'] : null);
        $option = $quote->ok() ? (filled($data['kurir'] ?? null) ? $quote->option((string) $data['kurir']) : ($quote->primaryCourier !== null ? $quote->option($quote->primaryCourier) : null) ?? ($quote->options[0] ?? null)) : null;
        $subtotal = $quote->ok() ? $quote->subtotal() : null;

        if ($option === null || $subtotal === null) {
            return $this->fail('kurir', 'Ongkir ke alamat ini belum bisa dihitung otomatis. Periksa alamatnya, atau pesan lewat WhatsApp.');
        }

        // Prompt AY: the affiliate this checkout counts for, from the attribution cookie only. Its buyer discount lowers
        // the price (never the commission); a self-referral gets no discount and its commission line is void.
        $referral = Referral::resolve($request, $phone, $parts, $address, $cart['lines']);
        $discount = min((int) ($referral['discount'] ?? 0), $subtotal);
        $total = $subtotal + $option->price - $discount;
        $payment = (string) $data['bayar'];

        if (($why = OrderGuard::refuse($store, $phone, (string) $request->ip(), $payment, $total)) !== null) {
            return $this->fail('bayar', $why);
        }

        $campaign = array_filter(array_intersect_key($data, array_flip(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'])));
        $name = (string) ($answers['lead']['name'] ?? 'Pembeli toko');
        [$lead, $created] = ($this->register)(['name' => $name, 'phone' => $phone, 'note' => $answers['lead']['note'] ?? null], 'Toko', 'store', null, $campaign, $cart['lines'][0]['product_id']);

        if ($spam['verdict'] === SpamGuard::SUSPECT) {
            SpamGuard::mark($lead, $created, $spam['reasons'], $request->userAgent());
        }

        if ($created) {
            PipelineConversions::rememberBrowserIds($lead, $data);
        }

        // What the lead already holds (App\Ai\ClosedOrder): the same order again, or another one while it is still open.
        $fullAddress = ClosedOrder::address($address, $parts['kecamatan'] ?? null, $quote);
        $isi = ClosedOrder::content($quote->items, $fullAddress, $option->courier, $payment);
        $stageKey = (new RetailStages)->keyOf($lead->stage);
        $ended = in_array($stageKey, [RetailStages::DONE, RetailStages::CANCELLED], true);
        $closed = ClosedOrder::closed($lead);
        $recorded = ClosedOrder::recorded($lead);

        if ($recorded !== null && ! $ended && ClosedOrder::same($recorded, $isi)) {
            $last = StoreOrder::query()->where('lead_id', $lead->getKey())->where('status', '!=', StoreOrder::CANCELLED)->latest('id')->first();

            return $last !== null ? ['ok' => true, 'order' => $last, 'duplicate' => true]
                : $this->fail('form', 'Pesanan yang sama sudah tercatat dan sedang kami proses. Kami hubungi lewat WhatsApp.');
        }

        $review = $recorded !== null && ! $ended && ! $closed;
        $status = $review ? StoreOrder::REVIEW : ($payment === 'cod' && $settings->codNeedsConfirmation() ? StoreOrder::COD_CHECK : StoreOrder::RECORDED);
        $crm = array_filter([
            'items' => Cart::quoteItems($cart['lines']), 'alamat' => $address, 'kecamatan' => $parts['kecamatan'] ?? null, 'kota' => $city, 'provinsi' => $province,
            'kode_pos' => $parts['kode_pos'] ?? null, 'kelurahan' => $parts['kelurahan'] ?? null, 'kurir' => $option->courier, 'nama' => $name, 'pembayaran' => $payment,
            'pesanan_baru' => $closed || $ended ? true : null,
        ], fn ($v) => $v !== null && $v !== '');

        try {
            $order = DB::transaction(function () use ($cart, $lead, $key, $status, $subtotal, $option, $total, $payment, $campaign, $data, $phone, $request, $crm, $answers, $referral, $discount) {
                $order = StoreOrder::query()->create([
                    'lead_id' => $lead->getKey(), 'number' => self::number(), 'token' => Str::random(40), 'idempotency_key' => $key, 'status' => $status,
                    'items' => array_map(fn ($l) => array_intersect_key($l, array_flip(['product_id', 'variant_id', 'name', 'variant', 'price', 'quantity', 'line_total'])), $cart['lines']),
                    'subtotal' => $subtotal, 'shipping_cost' => $option->price, 'shipping_discount' => $option->discount(), 'total' => $total, 'payment_type' => $payment,
                    'courier' => $option->courier, 'campaign' => $campaign ?: null, 'ref' => $data['ref'] ?? null,
                    'affiliate_id' => $referral !== null && $referral['self'] === null ? $referral['affiliate']->getKey() : null, 'affiliate_discount' => $discount,
                    'phone_hash' => OrderGuard::hash($phone), 'ip_hash' => OrderGuard::hash((string) $request->ip()),
                    'note' => filled($answers['lead']['note'] ?? null) ? mb_substr((string) $answers['lead']['note'], 0, 500) : null, 'crm_order' => $crm,
                ]);
                $this->stock->take(Cart::stockLines($cart['lines']), $lead, $order, 'store');

                if ($referral !== null) {
                    Referral::record($order, $referral);
                }

                return $order;
            });
        } catch (OutOfStock $e) {
            return $this->fail('cart', $e->getMessage().' Ubah jumlah atau pilih varian lain.');
        }

        try {
            $this->toCrm($order, $lead, $answers, $parts, $fullAddress, $name);
        } catch (Throwable $e) {
            report($e);
            $this->undo($order, 'pesanan toko gagal dicatat');

            return $this->fail('form', 'Pesanan belum bisa dicatat. Silakan coba lagi atau pesan lewat WhatsApp.');
        }

        return ['ok' => $order->status !== StoreOrder::CANCELLED, 'order' => $order->refresh()]
            + ($order->status === StoreOrder::CANCELLED ? ['errors' => ['form' => [(string) $order->note ?: 'Pesanan belum bisa dicatat. Silakan pesan lewat WhatsApp.']]] : []);
    }

    private function toCrm(StoreOrder $order, Lead $lead, array $answers, array $parts, string $fullAddress, string $name): void
    {
        $actor = $lead->owner ?? $lead->tenant->activeUsers()->wherePivot('role', Role::Admin->value)->first();
        $lines = implode(', ', array_map(fn ($l) => trim($l['name'].' '.($l['variant'] ?? '')).' x'.$l['quantity'], (array) $order->items));
        $summary = 'Pesanan toko '.$order->number.': '.$lines.'. Total '.ShippingQuote::rupiah((int) $order->total).' ('.($order->payment_type === 'cod' ? 'COD' : 'transfer').').'
            .($order->affiliate_discount > 0 ? ' Potongan afiliasi '.ShippingQuote::rupiah((int) $order->affiliate_discount).'.' : '')
            .($order->affiliate_id !== null ? ' Lewat afiliasi '.$order->affiliate?->nickname.' ('.$order->affiliate?->code.').' : '')
            .(filled($order->ref) ? ' Kode ref: '.$order->ref.'.' : '');

        if ($order->status === StoreOrder::REVIEW) {
            // Never written over the order the lead already holds: CS merges it or handles it as its own order.
            $lead->activities()->create(['type' => 'note', 'body' => $summary.' Lead ini masih punya pesanan tercatat yang belum dikirim, jadi pesanan toko ini TIDAK menimpanya. Cek dan proses manual (Pesanan toko > Perlu dicek CS).',
                'meta' => ['toko' => $order->getKey()]]);
            app(Alerts::class)->storeOrderReview($lead, $order->number);

            return;
        }

        // Another COD order of this buyer still waiting for its OK is replaced by this one: its stock goes back.
        foreach (StoreOrder::query()->where('lead_id', $lead->getKey())->where('status', StoreOrder::COD_CHECK)->whereKeyNot($order->getKey())->get() as $old) {
            $this->undo($old, 'diganti pesanan toko '.$order->number);
        }

        // A buyer whose last order is finished or cancelled orders again: the lead goes back into the order flow.
        $key = (new RetailStages)->keyOf($lead->stage);

        if (in_array($key, [RetailStages::DONE, RetailStages::CANCELLED], true) && ($target = (new RetailStages)->stage(RetailStages::ORDER)) !== null) {
            ($this->move)($lead, $target, $actor, [], 'pesanan baru dari toko '.$order->number);
            $lead->refresh();
        }

        $lead->forceFill(['shipping_address_parts' => $answers['lead']['shipping_address_parts'] ?? null])->save();
        $lead->activities()->create(['type' => 'note', 'body' => $summary, 'meta' => ['toko' => $order->getKey(), 'kampanye' => $order->campaign]]);
        $input = (array) $order->crm_order + ['toko' => $order->getKey()];

        if ($order->status === StoreOrder::COD_CHECK) {
            $result = ($this->record)($lead, $input + ['status' => RecordOrder::DRAFT], $actor, 'toko');

            if (($result['status'] ?? null) !== 'draft_tercatat') {
                $this->undo($order, (string) ($result['pesan'] ?? 'gagal dicatat'));

                return;
            }

            $this->cod->send($order, $lead->refresh(), $actor, $name, $fullAddress);

            return;
        }

        $result = ($this->record)($lead, $input, $actor, 'toko');

        if (($result['status'] ?? null) !== 'tercatat') {
            $this->undo($order, (string) ($result['pesan'] ?? 'gagal dicatat'));

            return;
        }

        $lead->refresh();
        $order->forceFill(['unique_code' => $lead->payment_unique_code, 'payment_amount' => $order->payment_type === 'transfer' ? ($lead->payment_amount ?? $order->total) : null])->save();
    }

    /** The order is cancelled and its stock goes back. */
    public function undo(StoreOrder $order, string $why, ?User $user = null): void
    {
        $order->forceFill(['status' => StoreOrder::CANCELLED, 'note' => mb_substr('Dibatalkan: '.$why, 0, 500)])->save();

        if (($reservation = $order->reservation()->first()) !== null) {
            $this->stock->release($reservation, 'pesanan toko '.$order->number.' batal: '.$why, user: $user);
        }
    }

    /** TK-301126-K7Q2: the day and four letters/digits nobody guesses in a row. */
    public static function number(): string
    {
        do {
            $number = 'TK-'.now()->format('dmy').'-'.Str::upper(Str::random(4));
        } while (StoreOrder::query()->where('number', $number)->exists());

        return $number;
    }

    /** @return array{ok: false, errors: array<string, list<string>>} */
    private function fail(string $field, string $message): array
    {
        return ['ok' => false, 'errors' => [$field => [$message]]];
    }
}
