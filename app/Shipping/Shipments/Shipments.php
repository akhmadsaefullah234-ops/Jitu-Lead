<?php

namespace App\Shipping\Shipments;

use App\Ai\AdminAmounts;
use App\Automation\StageAutomation;
use App\Enums\StageType;
use App\Jobs\CreateShipment;
use App\Jobs\FetchShipmentAwb;
use App\Jobs\SaveShipmentLabel;
use App\Leads\AddressCheck;
use App\Leads\ChatShippingDetails;
use App\Models\CarrierAccount;
use App\Models\Lead;
use App\Models\Property;
use App\Models\Shipment;
use App\Models\ShipmentNotice;
use App\Models\User;
use App\Shipping\Carriers\CallbackEvent;
use App\Shipping\Carriers\CarrierException;
use App\Shipping\Carriers\CarrierLocation;
use App\Shipping\Carriers\CarrierProvider;
use App\Shipping\Carriers\CarrierRate;
use App\Shipping\Carriers\Carriers;
use App\Shipping\Carriers\ListsOrders;
use App\Shipping\Carriers\OrderRequest;
use App\Shipping\Carriers\RateRequest;
use App\Shipping\Carriers\RemoteOrder;
use App\Shipping\Carriers\ShipmentStatus;
use App\Shipping\Carriers\TrackEvent;
use App\Shipping\Carriers\TrackResult;
use App\Shipping\Carriers\ValidatesPhones;
use App\Shipping\ShippingItem;
use App\Shipping\ShippingPromos;
use App\Shipping\ShippingSettings;
use App\Shipping\ZoneShippingRates;
use App\Support\CurrentTenant;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Booking and following parcels for a shop's leads, on whichever provider the agency picked
 * (App\Shipping\Carriers\Carriers). Must run inside the tenant.
 *
 * - draft(): checks the order (name, number, full address, products and quantity), maps the address to the
 *   provider's place list, weighs it (the catalogue weights, rounded up per kg), prices it and works out what
 *   the courier collects on delivery (COD: items + the shipping charged to the buyer + the provider's COD fee).
 * - book(): one row per order with a stable number "JL-{tenant}-{lead}-{n}"; a double click or retry finds
 *   the same row. The calls themselves run on the queue (App\Jobs\CreateShipment).
 * - place(): order, then tracking number; awbIssued() hands the number to the existing tracking flow
 *   (StageAutomation::shipped: the buyer gets it on WhatsApp once, the lead moves to Dikemas & dikirim).
 * - apply(): a status from a callback or tracking; earlier statuses that arrive late change nothing.
 */
class Shipments
{
    public function __construct(private CurrentTenant $current, private StatusNotices $notices) {}

    public function account(): ?CarrierAccount
    {
        return Carriers::configured($this->current->get()) ? Carriers::account($this->current->get()) : null;
    }

    public function provider(): CarrierProvider
    {
        return Carriers::for($this->current->get()) ?? throw new CarrierException('Pengiriman otomatis belum diatur di Pengaturan & Alat > Pengaturan pengiriman.', CarrierException::AUTH);
    }

    // ---- Preview -------------------------------------------------------------------------------------------

    /** The ways of paying "Buat resi" asks the agent to pick from when the lead's is unknown or only read from the chat. */
    public const PAYMENTS = ['cod' => 'COD (bayar di tempat)', 'transfer' => 'Transfer (sudah lunas)'];

    /**
     * How the buyer pays, as far as "Buat resi" may trust it: what the agent picked in the preview, else the lead's
     * own when an agent, the order form or a confirmed order set it. Never assumed: blank or only read from the
     * chat is null, and the agent has to pick.
     */
    public static function payment(Lead $lead, ?string $choice = null): ?string
    {
        if (isset(self::PAYMENTS[$choice])) {
            return $choice;
        }

        return filled($lead->payment_type) && $lead->payment_type_source === null ? (string) $lead->payment_type : null;
    }

    /** Paid in advance (transfer, QRIS…) but nobody has seen the money: no paid_at and no proof of payment. */
    public static function unpaid(Lead $lead, ?string $payment): bool
    {
        return $payment !== null && $payment !== 'cod' && $lead->paid_at === null && $lead->payment_proof_at === null;
    }

    /** Prompt BC: a transfer (not COD) whose buyer sent a proof that nobody has marked "Pembayaran diterima" yet. */
    public static function proofWaiting(Lead $lead, ?string $payment): bool
    {
        return $payment !== null && $payment !== 'cod' && $lead->paid_at === null && $lead->payment_proof_at !== null;
    }

    /**
     * Prompt BC: a person (never the automatic resi, never the AI) who makes or links a resi for a transfer whose
     * proof waits has checked the money: the "Pembayaran diterima" path runs, noted as coming from the resi. The
     * Buat resi and Hubungkan resi dialogs say so before the button is pressed. True when it was recorded.
     */
    public function paymentCheckedByResi(Lead $lead, ?User $actor, bool $cod, string $how): bool
    {
        if ($actor === null || ! self::proofWaiting($lead, $cod ? 'cod' : 'transfer')) {
            return false;
        }

        $automation = app(StageAutomation::class);

        if (! $automation->canConfirmPayment($lead)) {
            return false;
        }

        $automation->paymentReceived($lead, $actor, $how);

        return true;
    }

    /** What the chat says about paying, for the agent to confirm: the lead's unconfirmed one, else read from the messages. */
    public function paymentSuggestion(Lead $lead): ?string
    {
        if (filled($lead->payment_type) && $lead->payment_type_source !== null) {
            return (string) $lead->payment_type;
        }

        if (filled($lead->payment_type)) {
            return null;
        }

        $found = app(ChatShippingDetails::class)->fromConversation($lead, save: false);

        return $found['changes']['payment_type'] ?? null;
    }

    /** @param  array{location_id?: ?string, rate_code?: ?string, payment?: ?string}  $choice  what the agent picked in the preview */
    public function draft(Lead $lead, array $choice = []): ShipmentDraft
    {
        $account = $this->account();
        $draft = new ShipmentDraft;
        $draft->shipmentType = (string) ($account?->setting('shipment_type') ?: 'PICKUP');

        if ($account === null) {
            $draft->problems[] = 'Pengiriman otomatis belum diatur di Pengaturan & Alat > Pengaturan pengiriman.';

            return $draft;
        }

        foreach (['sender_name' => 'nama toko pengirim', 'sender_phone' => 'nomor HP pengirim', 'sender_address' => 'alamat pengirim', 'origin_id' => 'lokasi asal Everpro', 'origin_postal' => 'kode pos asal (pilih ulang lokasi asal)'] as $key => $label) {
            if (blank($key === 'origin_postal' ? $this->originPostal($account) : $account->setting($key))) {
                $draft->problems[] = 'Lengkapi '.$label.' di Pengaturan & Alat > Pengaturan pengiriman.';
            }
        }

        $edit = array_filter((array) ($choice['edit'] ?? []), fn ($v) => $v !== null && $v !== '');
        $rp = fn (?int $v) => 'Rp'.number_format((int) $v, 0, ',', '.');
        $draft->problems = array_merge($draft->problems, $this->leadProblems($lead));
        $draft->items = $this->items($lead);
        $draft->goodsTotal = array_sum(array_map(fn ($i) => $i['price'] * $i['quantity'], $draft->items));

        // An order recorded from the admin's details (App\Ai\AdminAmounts): the goods are the agreed total less the
        // agreed shipping, so the courier collects that total, as the buyer was told.
        if ($draft->items !== [] && ($agreed = AdminAmounts::recorded($lead)) !== null && $agreed['total'] > $agreed['ongkir']) {
            $draft->goodsTotal = $agreed['total'] - $agreed['ongkir'];
        }
        $draft->itemValue = $draft->goodsTotal;
        $draft->description = Str::limit(implode(', ', array_map(fn ($i) => $i['name'].' x'.$i['quantity'], $draft->items)), 150, '');
        $draft->weightGrams = $this->weight($lead);
        $draft->dimensions = $this->dimensions($lead);
        $draft->note = self::addressNote($lead);
        $draft->insurance = (bool) $account->setting('insurance', false);

        // What the agent changed in the form, each against what was calculated
        $use = function (string $key, string $label, mixed $value, ?callable $show = null) use ($draft, $edit) {
            if (! array_key_exists($key, $edit) || $edit[$key] == $value) {
                return $value;
            }

            $draft->edits[$label] = [$show ? $show($value) : $value, $show ? $show($edit[$key]) : $edit[$key]];

            return $edit[$key];
        };
        $kg = fn ($g) => rtrim(rtrim(number_format(((int) $g) / 1000, 2, ',', '.'), '0'), ',').' kg';
        $draft->description = Str::limit(trim((string) $use('description', 'Isi paket', $draft->description)), 150, '');
        $draft->itemValue = (int) $use('item_value', 'Nilai barang', $draft->itemValue, $rp);
        $draft->weightGrams = (int) $use('weight_grams', 'Berat', $draft->weightGrams, $kg);
        $draft->note = $use('note', 'Catatan kurir', $draft->note, fn ($v) => filled($v) ? $v : '-') ?: null;
        $draft->insurance = (bool) $use('insurance', 'Asuransi', $draft->insurance, fn ($v) => $v ? 'ya' : 'tidak');

        if (isset($edit['length'], $edit['width'], $edit['height'])) {
            $dims = ['length' => (int) $edit['length'], 'width' => (int) $edit['width'], 'height' => (int) $edit['height']];
            $show = fn (?array $d) => $d ? $d['length'].'×'.$d['width'].'×'.$d['height'].' cm' : '-';

            if ($dims !== $draft->dimensions) {
                $draft->edits['Dimensi'] = [$show($draft->dimensions), $show($dims)];
                $draft->dimensions = $dims;
            }
        }

        if ($draft->weightGrams <= 0) {
            $draft->problems[] = 'Berat paket harus lebih dari 0 kg.';
        }
        $draft->payment = self::payment($lead, $choice['payment'] ?? null);
        $draft->cod = $draft->payment === 'cod';
        $draft->unpaid = self::unpaid($lead, $draft->payment);

        if ($draft->payment === null) {
            $draft->problems[] = 'Cara bayar belum dipastikan: pilih COD atau Transfer (sudah lunas).';
        }

        if ($draft->items === []) {
            $draft->problems[] = 'Produk dan jumlah pesanan belum diisi di lead.';
        } elseif ($draft->goodsTotal <= 0 && $draft->itemValue <= 0) {
            $draft->problems[] = 'Nilai barang belum diketahui: isi harga produk di katalog atau di pesanan lead.';
        }

        if ($draft->problems !== []) {
            return $draft;
        }

        try {
            $provider = $this->provider();

            // A number the provider would refuse is said here, before it is called.
            if ($provider instanceof ValidatesPhones && ($phones = $provider->phoneProblems((string) $account->setting('sender_phone'), $lead->phone)) !== []) {
                $draft->problems = $phones;

                return $draft;
            }

            [$draft->destination, $draft->candidates] = $this->destination($provider, $lead, $choice['location_id'] ?? null);

            if ($draft->destination === null) {
                $draft->problems[] = $draft->candidates === []
                    ? 'Alamat pembeli tidak ditemukan di daftar lokasi Everpro. Periksa kecamatan, kelurahan dan kode pos di lead.'
                    : 'Pilih kelurahan tujuan yang tepat dari daftar.';

                return $draft;
            }

            if (blank($draft->destination->postalCode)) {
                $draft->problems[] = 'Kode pos kelurahan tujuan tidak diketahui. Isi kode pos di alamat lead.';

                return $draft;
            }

            $draft->rates = $provider->rates(new RateRequest(
                (string) $account->setting('origin_id'), $draft->destination->id, $draft->weightGrams, $draft->itemValue, $draft->cod,
                $draft->insurance, $draft->shipmentType, $draft->dimensions,
                (string) $this->originPostal($account), $draft->destination->postalCode, $this->originSubDistrict($account), $draft->destination->subDistrict ?: null,
                $draft->cod ? (int) ($edit['cod_amount'] ?? $draft->goodsTotal + (int) ($edit['charged'] ?? $lead->shipping_cost ?? 0)) : null,
            ));
        } catch (CarrierException $e) {
            $draft->problems[] = $e->getMessage();

            return $draft;
        }

        $wanted = $choice['rate_code'] ?? null;
        $draft->rate = collect($draft->rates)->first(fn (CarrierRate $r) => $wanted !== null && $r->key() === $wanted)
            ?? collect($draft->rates)->first(fn (CarrierRate $r) => $wanted !== null && $r->code === $wanted)
            ?? collect($draft->rates)->first(fn (CarrierRate $r) => $r->matches($lead->courier))
            ?? collect($draft->rates)->first(fn (CarrierRate $r) => $r->matches((string) $account->setting('service', 'JNE REG')));

        if ($draft->rate === null) {
            $draft->problems[] = $draft->rates === [] ? 'Tidak ada kurir yang melayani tujuan ini.' : 'Pilih kurir dan layanan.';

            return $draft;
        }

        // What the buyer was charged (already after the product's shipping promo), else the courier's price less
        // that promo. Everpro is still paid its own price; the difference is the shop's subsidy.
        // The agent may change both (what was agreed in the chat); each change is kept with what was calculated.
        [$off, $promo] = ShippingPromos::best($this->shippingItems($lead), $draft->destination->province ?: $lead->shipping_province, $draft->rate->price);
        $draft->promoCharged = $draft->rate->price - $off;
        $draft->recordedCharged = $lead->shipping_cost !== null ? (int) $lead->shipping_cost : null;
        $draft->recordedSource = $draft->recordedCharged !== null ? $lead->shipping_cost_source : null;
        $draft->charged = (int) $use('charged', 'Ongkir ditagih', $draft->recordedCharged ?? $draft->promoCharged, $rp);
        $draft->promo = $draft->charged === $draft->promoCharged ? $promo : null;
        $draft->calculatedCod = $draft->cod ? $draft->goodsTotal + $draft->charged + $draft->rate->codFee : 0;
        $draft->codAmount = $draft->cod ? (int) $use('cod_amount', 'Total COD', $draft->calculatedCod, $rp) : 0;

        if ($draft->charged < 0 || ($draft->cod && $draft->codAmount <= 0)) {
            $draft->problems[] = $draft->charged < 0 ? 'Ongkir ditagih tidak boleh minus.' : 'Total COD harus lebih dari Rp0.';
        }

        if ($draft->shipmentType === 'PICKUP') {
            try {
                $draft->pickupTimes = $this->provider()->pickupTimes($draft->rate->code);
            } catch (CarrierException $e) {
                report($e);
            }
        }

        return $draft;
    }

    /** The sender's postal code: kept with the origin, else the one at the end of its label ("... (17540)"). */
    public static function originPostal(CarrierAccount $account): ?string
    {
        $code = (string) $account->setting('origin_postal');

        return preg_match('/^\d{5}$/', $code) ? $code : (preg_match('/\((\d{5})\)\s*$/', (string) $account->setting('origin_label'), $m) ? $m[1] : null);
    }

    /** The sender's kelurahan: kept with the origin, else the first part of its label ("Sekeloa, Coblong, ..."). */
    public static function originSubDistrict(CarrierAccount $account): ?string
    {
        $name = $account->setting('origin_sub_district') ?: preg_replace('/\s*\(\d{5}\)\s*$/', '', explode(',', (string) $account->setting('origin_label'))[0]);

        return filled($name) ? trim((string) $name) : null;
    }

    /**
     * The courier's address note: the landmark, and the house number when the address text does not have it (one
     * typed in "Buat resi" or in its own form box).
     */
    public static function addressNote(Lead $lead): ?string
    {
        $parts = (array) $lead->shipping_address_parts;
        $house = trim((string) ($parts['house'] ?? ''));
        $text = (string) $lead->shipping_address;
        $house = $house !== '' && ! preg_match('/\b(?:no|nomor|nmr)\b\.?\s*'.preg_quote(preg_replace('/^(?:no|nomor|nmr)\.?\s*/iu', '', $house), '/').'(?![\p{L}\p{N}])/iu', $text)
            ? (preg_match('/^\d/', $house) ? 'No. '.$house : $house) : '';
        $note = implode(', ', array_filter([$house, trim((string) ($parts['landmark'] ?? ''))], fn ($v) => $v !== ''));

        return $note !== '' ? $note : null;
    }

    /** @return list<string> */
    public function leadProblems(Lead $lead): array
    {
        $problems = [];
        $parts = (array) $lead->shipping_address_parts;

        if (blank($lead->name) || mb_strlen(trim($lead->name)) < 2) {
            $problems[] = 'Nama penerima belum diisi.';
        }

        if (PhoneNumber::whatsapp($lead->phone) === null) {
            $problems[] = 'Nomor HP penerima tidak valid: perbaiki nomor HP lead (10–15 angka, mis. 0812…).';
        }

        if (mb_strlen(trim((string) $lead->shipping_address)) < 10) {
            $problems[] = 'Alamat kirim lengkap belum diisi.';
        } elseif (blank($parts['kode_pos'] ?? null) && blank($parts['kecamatan'] ?? null)) {
            $problems[] = 'Kecamatan atau kode pos tujuan belum diisi di alamat lead.';
        }

        // Without RT/RW (a dusun address, RT/RW 0/000) the courier needs a house number or a landmark.
        if (mb_strlen(trim((string) $lead->shipping_address)) >= 10 && ($missing = AddressCheck::problem($parts, $lead->shipping_address)) !== null) {
            $problems[] = $missing;
        }

        return $problems;
    }

    /** @return list<array{name: string, quantity: int, price: int, product_id: ?int}> */
    public function items(Lead $lead): array
    {
        $items = [];

        foreach ((array) $lead->order_items as $item) {
            $quantity = (int) ($item['quantity'] ?? $item['jumlah'] ?? 0);
            $name = trim((string) ($item['name'] ?? $item['produk'] ?? ''));

            if ($quantity > 0 && $name !== '') {
                $items[] = ['name' => trim($name.' '.($item['variant'] ?? '')), 'quantity' => $quantity, 'price' => (int) ($item['price'] ?? 0), 'product_id' => isset($item['product_id']) ? (int) $item['product_id'] : null];
            }
        }

        if ($items === [] && $lead->property_id !== null) {
            $product = $lead->property;
            $items[] = ['name' => trim(($product?->name ?? 'Pesanan').' '.$lead->variant), 'quantity' => max(1, (int) $lead->quantity), 'price' => (int) ($product?->price_from ?? 0), 'product_id' => $lead->property_id];
        }

        return $items;
    }

    /** The billable weight in grams: the catalogue weight of every item (or the default), rounded up per whole kg. */
    public function weight(Lead $lead): int
    {
        return (new ZoneShippingRates(ShippingSettings::of($this->current->get())))->weight($this->shippingItems($lead))[2] * 1000;
    }

    /** @return list<ShippingItem> the order's items with their catalogue products */
    private function shippingItems(Lead $lead): array
    {
        $products = Property::query()->whereIn('id', array_filter(array_column($this->items($lead), 'product_id')))->get()->keyBy('id');

        return array_map(fn ($i) => new ShippingItem($products[$i['product_id']] ?? null, $i['name'], null, $i['quantity']), $this->items($lead));
    }

    private function dimensions(Lead $lead): ?array
    {
        $product = $lead->property;

        return $product && $product->length_cm && $product->width_cm && $product->height_cm
            ? ['length' => (int) $product->length_cm, 'width' => (int) $product->width_cm, 'height' => (int) $product->height_cm * max(1, (int) $lead->quantity)]
            : null;
    }

    /**
     * The provider's place for the buyer's address: by postal code, then by kelurahan/kecamatan/kota. Certain only
     * when one place matches the kelurahan (or only one comes back); otherwise the agent picks.
     *
     * @return array{0: ?CarrierLocation, 1: list<CarrierLocation>}
     */
    public function destination(CarrierProvider $provider, Lead $lead, ?string $chosen = null): array
    {
        $parts = (array) $lead->shipping_address_parts;

        // Matched before (ProviderLocations: "pasti", from the address or an agent's earlier choice): no new search.
        if (blank($chosen) && ($known = ProviderLocations::place($lead)) !== null) {
            return [$known, ProviderLocations::candidates($lead) ?: [$known]];
        }

        $area = implode(', ', array_filter([$parts['kelurahan'] ?? null, $parts['kecamatan'] ?? null, $parts['kota'] ?? null], fn ($v) => is_string($v) && trim($v) !== ''));
        $candidates = $provider->locations($parts['kode_pos'] ?? null, $area ?: null);

        if (filled($chosen) && ! collect($candidates)->contains(fn (CarrierLocation $l) => $l->id === (string) $chosen)) {
            $candidates = [...$candidates, ...ProviderLocations::candidates($lead)];
        }

        if ($candidates === [] && filled($parts['kode_pos'] ?? null) && $area !== '') {
            $candidates = $provider->locations(null, $area);
        }

        if (filled($chosen)) {
            return [collect($candidates)->first(fn (CarrierLocation $l) => $l->id === (string) $chosen), $candidates];
        }

        $norm = fn (?string $v) => trim(preg_replace('/^(kel(urahan)?|desa|ds|kec(amatan)?)\.?\s+/i', '', mb_strtolower(trim((string) $v))));
        $kelurahan = $norm($parts['kelurahan'] ?? null);
        $kecamatan = $norm($parts['kecamatan'] ?? null);

        $matches = collect($candidates)->filter(fn (CarrierLocation $l) => $kelurahan !== '' && $norm($l->subDistrict) === $kelurahan
            && ($kecamatan === '' || $l->district === null || $norm($l->district) === $kecamatan))->values();

        if ($matches->count() === 1) {
            return [$matches->first(), $candidates];
        }

        return [count($candidates) === 1 && $kelurahan === '' ? $candidates[0] : null, $candidates];
    }

    // ---- Booking -------------------------------------------------------------------------------------------

    /**
     * Keeps the parcel and queues the provider calls. A lead with a parcel still open gets that parcel back.
     *
     * @return array{0: Shipment, 1: bool} the parcel, and whether it is new
     */
    public function book(Lead $lead, ShipmentDraft $draft, ?User $actor = null, bool $automatic = false): array
    {
        if (! $draft->ok()) {
            throw new CarrierException(implode(' ', $draft->problems) ?: 'Data kiriman belum lengkap.');
        }

        $account = $this->account();

        $result = DB::transaction(function () use ($lead, $draft, $account, $actor, $automatic) {
            Lead::query()->whereKey($lead->getKey())->lockForUpdate()->first();
            $open = Shipment::query()->where('lead_id', $lead->getKey())->whereIn('state', [Shipment::PENDING, Shipment::ORDERED, Shipment::SHIPPED])->latest('id')->first();

            if ($open !== null) {
                return [$open, false];
            }

            $retry = Shipment::query()->where('lead_id', $lead->getKey())->where('state', Shipment::FAILED)->whereNull('order_id')->latest('id')->first();
            // Deleted parcels count too: an order number is never given out twice.
            $sequence = (int) Shipment::withTrashed()->where('lead_id', $lead->getKey())->max('sequence') + 1;
            $attributes = [
                'provider' => $account->provider, 'courier' => $draft->rate->name(), 'rate_code' => $draft->rate->code, 'state' => Shipment::PENDING, 'error' => null,
                'is_cod' => $draft->cod, 'cod_amount' => $draft->cod ? $draft->codAmount : null, 'price' => $draft->rate->price, 'charged' => $draft->charged,
                'weight_grams' => $draft->weightGrams, 'automatic' => $automatic,
                'request' => [
                    'destination' => $draft->destination->toArray(), 'item_value' => $draft->itemValue, 'description' => $draft->description,
                    'pickup_time' => $draft->pickupTimes[0] ?? null, 'shipment_type' => $draft->shipmentType, 'by' => $actor?->getKey(), 'rate' => $draft->rate->meta,
                    'dimensions' => $draft->dimensions, 'note' => $draft->note, 'insurance' => $draft->insurance, 'edits' => $draft->edits ?: null,
                    // When the rate (and its signature) was fetched: kept to tell an expired signature from a changed value.
                    'rated_at' => now()->toIso8601String(),
                ],
            ];

            if ($retry !== null) {
                $retry->forceFill($attributes)->save();

                return [$retry, true];
            }

            $shipment = Shipment::query()->create($attributes + [
                'lead_id' => $lead->getKey(), 'sequence' => $sequence,
                'client_order_no' => 'JL-'.$this->current->id().'-'.$lead->getKey().'-'.$sequence,
            ]);

            return [$shipment, true];
        });

        if ($result[1]) {
            $lead->activities()->create(['user_id' => $actor?->getKey(), 'type' => 'note', 'body' => ($automatic ? 'Otomatis membuat' : 'Membuat').' kiriman '.$result[0]->courier.' lewat '.config('carriers.labels.'.$result[0]->provider, $result[0]->provider).' ('.$result[0]->client_order_no.').']);

            if (! $automatic) {
                $this->paymentCheckedByResi($lead, $actor, $draft->cod, 'pembuatan resi '.$result[0]->client_order_no);
            }
            CreateShipment::dispatch($result[0]->getKey(), $this->current->id());
        }

        return $result;
    }

    /**
     * "Coba lagi": a parcel the provider refused is sent again as it was (the details the agent checked or changed,
     * the same order number), once the cause is fixed. Never while the lead has another parcel on its way.
     */
    public function retry(Shipment $shipment, ?User $actor = null, ?string $orderNo = null): void
    {
        // Marked failed, but booked at the provider after all (it answered with its own number): never booked twice.
        // Or the agent picked which of several equally good orders is this parcel's.
        $provider = ! $shipment->manual() && ($orderNo !== null || $shipment->state === Shipment::FAILED) ? Carriers::for($this->current->get()) : null;
        $remote = null;

        if ($provider instanceof ListsOrders) {
            $remote = filled($orderNo) ? $provider->findOrder($orderNo, 3) : $this->remoteOrder($provider, $shipment);

            if (filled($orderNo) && $remote === null) {
                throw new CarrierException('Order Everpro '.$orderNo.' tidak ditemukan di daftar order.');
            }
        }

        // Still short: said again with today's numbers, and nothing is sent.
        if ($shipment->waitingBalance()) {
            $balance = $this->checkBalance($this->account(), $this->provider());

            if ($balance !== null && $balance < $this->balanceNeeded($shipment)) {
                $message = self::balanceMessage($this->balanceNeeded($shipment), $balance);
                $shipment->forceFill(['error' => $message])->save();

                throw new CarrierException($message, CarrierException::BALANCE);
            }
        }

        $retried = DB::transaction(function () use ($shipment, $remote) {
            Lead::query()->whereKey($shipment->lead_id)->lockForUpdate()->first();
            $fresh = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->first();

            if ($fresh === null || ! $fresh->retryable()) {
                throw new CarrierException('Kiriman ini tidak bisa dicoba ulang.');
            }

            if (Shipment::query()->where('lead_id', $fresh->lead_id)->whereKeyNot($fresh->getKey())->whereIn('state', [Shipment::PENDING, Shipment::ORDERED, Shipment::SHIPPED])->exists()) {
                throw new CarrierException('Lead ini sudah punya kiriman lain yang aktif.');
            }

            // Refused before booking (or held for balance before ordering): booked under the same number. Booked but no
            // tracking number: only asked for it again.
            $fresh->forceFill(match (true) {
                $fresh->state === Shipment::PENDING && $remote === null => ['error' => null, 'balance_wait_at' => null],
                $fresh->state === Shipment::FAILED && $remote === null => ['state' => Shipment::PENDING, 'error' => null, 'balance_wait_at' => null],
                default => ['state' => Shipment::ORDERED, 'error' => null, 'balance_wait_at' => null, 'request' => array_diff_key((array) $fresh->request, ['awb_tries' => 1, 'order_candidates' => 1])],
            })->save();

            if ($remote !== null) {
                $this->keepRemote($fresh, $remote);
            }

            return $fresh;
        });

        $retried->lead->activities()->create(['user_id' => $actor?->getKey(), 'type' => 'note', 'body' => 'Mencoba lagi kiriman '.$retried->client_order_no.' ('.$retried->courier.').']);
        $this->autoResumed($retried);
        CreateShipment::dispatch($retried->getKey(), $this->current->id());
    }

    // ---- Waiting for balance ("Menunggu saldo") -----------------------------------------------------------

    /** What the provider takes from the balance for this parcel: its own shipping price (and insurance). */
    public function balanceNeeded(Shipment $shipment): int
    {
        $insurance = (bool) data_get($shipment->request, 'insurance') ? (int) data_get($shipment->request, 'rate.insurance_price', 0) : 0;

        return max(0, (int) $shipment->price) + max(0, $insurance);
    }

    public static function balanceMessage(int $needed, ?int $balance): string
    {
        $rp = fn (int $v) => 'Rp '.number_format($v, 0, ',', '.');

        return 'Saldo Everpro tidak cukup (perlu '.$rp($needed).($balance !== null ? ', saldo '.$rp($balance) : '').'). Isi saldo lalu tekan Coba lagi.';
    }

    /** The provider's balance now (kept on the account for the warnings), or null when it cannot say. */
    public function checkBalance(?CarrierAccount $account, CarrierProvider $provider): ?int
    {
        try {
            $balance = $provider->balance();
        } catch (CarrierException) {
            return null;
        }

        if ($balance !== null && $account !== null) {
            $account->forceFill(['balance' => $balance, 'balance_at' => now()])->save();
        }

        return $balance;
    }

    /**
     * The balance does not cover the parcel: it waits ("Menunggu saldo") with what is needed and what there is, and
     * the admins are told once (bell, email). The provider's own words are kept on the parcel and in the lead note.
     */
    public function waitForBalance(Shipment $shipment, ?int $balance = null, ?CarrierException $e = null): void
    {
        $needed = $this->balanceNeeded($shipment);
        $balance ??= $this->checkBalance($this->account(), $this->provider());
        $message = self::balanceMessage($needed, $balance);
        $first = $shipment->balance_wait_at === null;
        $request = (array) $shipment->request;

        if ($e?->providerMessage !== null) {
            $request['provider_error'] = ['message' => mb_substr($e->providerMessage, 0, 250), 'status' => $e->httpStatus, 'at' => now()->toIso8601String()];
        }

        $shipment->forceFill(['balance_wait_at' => $shipment->balance_wait_at ?? now(), 'balance_needed' => $needed, 'error' => $message, 'request' => $request])->save();

        if (! $first) {
            return;
        }

        $lead = $shipment->lead;
        $said = $e?->providerMessage !== null ? ' Jawaban '.config('carriers.labels.'.$shipment->provider, 'penyedia').': "'.mb_substr($e->providerMessage, 0, 200).'"'.($e->httpStatus ? ' ('.$e->httpStatus.')' : '').'.' : '';
        $lead->activities()->create(['type' => 'note', 'body' => 'Kiriman '.$shipment->client_order_no.' menunggu saldo: '.$message.$said
            .($shipment->order_id === null ? ' Order belum dibuat di '.config('carriers.labels.'.$shipment->provider, 'penyedia').'.' : '').' Dicoba lagi otomatis setelah saldo cukup.']);

        if ($shipment->automatic) {
            $lead->forceFill(['auto_shipment_state' => AutoShipments::WAITING_BALANCE, 'auto_shipment_note' => Str::limit('Resi otomatis menunggu saldo: '.$message, 490, '')])->save();
        }

        $this->notices->alertAdmins($shipment, $shipment->automatic ? 'Resi otomatis menunggu saldo Everpro' : 'Kiriman menunggu saldo Everpro',
            $message.' Dicoba lagi otomatis setelah saldo cukup (dicek tiap 10 menit).', mail: true);
        Log::warning('Shipment waits for balance', ['tenant' => $this->current->id(), 'shipment' => $shipment->getKey(), 'needed' => $needed, 'balance' => $balance]);
    }

    /**
     * Every 10 minutes while parcels wait (shipping:balance-wait): the balance is read once and the parcels it covers
     * are sent again, oldest first; the rest keep waiting. Returns how many were sent again.
     */
    public function resumeWaiting(): int
    {
        $waiting = Shipment::query()->tab('balance')->with('lead')->orderBy('balance_wait_at')->orderBy('id')->get();

        if ($waiting->isEmpty() || ($account = $this->account()) === null || ! $account->hasCredentials()) {
            return 0;
        }

        $balance = $this->checkBalance($account, $this->provider());

        if ($balance === null) {
            return 0;
        }

        $resumed = 0;

        foreach ($waiting as $shipment) {
            $needed = $this->balanceNeeded($shipment);

            // In order: a later, cheaper parcel never jumps the queue.
            if ($needed > $balance) {
                $shipment->forceFill(['error' => self::balanceMessage($needed, $balance)])->save();

                break;
            }

            $balance -= $needed;
            $updated = DB::transaction(function () use ($shipment) {
                $fresh = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->first();

                if ($fresh === null || ! $fresh->waitingBalance()) {
                    return false;
                }

                // Never a second order: one already made is only asked for its tracking number.
                $fresh->forceFill(['error' => null, 'balance_wait_at' => null, 'request' => array_diff_key((array) $fresh->request, ['awb_tries' => 1])])->save();

                return true;
            });

            if (! $updated) {
                continue;
            }

            $shipment->lead->activities()->create(['type' => 'note', 'body' => 'Saldo '.config('carriers.labels.'.$shipment->provider, 'penyedia').' sudah cukup: kiriman '.$shipment->client_order_no.' dicoba lagi otomatis.']);
            $this->autoResumed($shipment);
            CreateShipment::dispatch($shipment->getKey(), $this->current->id());
            $resumed++;
        }

        return $resumed;
    }

    /** An automatic resi that waited for balance is on its way again. */
    private function autoResumed(Shipment $shipment): void
    {
        $lead = $shipment->lead;

        if ($shipment->automatic && $lead !== null && $lead->auto_shipment_state === AutoShipments::WAITING_BALANCE) {
            $lead->forceFill(['auto_shipment_state' => AutoShipments::DONE, 'auto_shipment_note' => 'Dicoba lagi setelah saldo cukup.'])->save();
        }
    }

    /** The account's balance is known and below the agency's warning level (Pengaturan > Pengiriman). */
    public static function lowBalance(?CarrierAccount $account): bool
    {
        return $account !== null && $account->balance !== null && $account->balance < self::lowBalanceLevel($account);
    }

    public static function lowBalanceLevel(?CarrierAccount $account): int
    {
        return max(0, (int) ($account?->setting('low_balance') ?? config('carriers.low_balance', 100000)));
    }

    /** The provider calls for a booked parcel (runs on the queue). Safe to run again: the order number is the same. */
    public function place(Shipment $shipment): void
    {
        if (! in_array($shipment->state, [Shipment::PENDING, Shipment::ORDERED], true)) {
            return;
        }

        $account = $this->account() ?? throw new CarrierException('Pengiriman otomatis belum diatur.', CarrierException::AUTH);
        $provider = $this->provider();
        $lead = $shipment->lead;
        $shipment->forceFill(['attempts' => $shipment->attempts + 1])->save();

        if ($shipment->state === Shipment::PENDING && ! $shipment->is_cod) {
            // Prepaid: the shipping is paid from the balance. Not enough: no order at the provider (none left
            // orphaned), the parcel waits for the balance instead.
            $balance = $this->checkBalance($account, $provider);

            if ($balance !== null && $balance < $this->balanceNeeded($shipment)) {
                $this->waitForBalance($shipment, $balance);

                return;
            }
        }

        if ($shipment->state === Shipment::PENDING) {
            try {
                $order = $provider->createOrder($this->orderRequest($shipment, $account, $lead));
            } catch (CarrierException $e) {
                // Prompt BC: Everpro refused the rate's signature. Only when it surely made no order: a fresh rate
                // with the same values as the order, and one more try. Never a second order.
                if (! $this->freshRateAfterSignKey($shipment, $provider, $account, $e)) {
                    throw $e;
                }

                $order = $provider->createOrder($this->orderRequest($shipment, $account, $lead));
            }

            $shipment->forceFill(array_filter([
                'state' => Shipment::ORDERED, 'order_id' => $order->orderId, 'price' => $order->price, 'cod_amount' => $shipment->is_cod ? ($order->codAmount ?? $shipment->cod_amount) : null,
            ], fn ($v) => $v !== null))->save();

            if ($order->awb !== null) {
                $this->awbIssued($shipment, $order->awb);

                return;
            }
        }

        if ($provider instanceof ListsOrders) {
            // Booked under the provider's own number: found again in its order list, then generated by that number.
            [$remote, $choices] = $this->remoteMatch($provider, $shipment);
            $awb = $remote?->awb;

            if ($remote === null && $choices !== []) {
                $this->askWhichOrder($shipment, $choices);

                return;
            }

            if ($remote !== null) {
                $this->keepRemote($shipment, $remote);

                if ($awb === null && data_get($shipment->request, 'awb_requested_for') !== $remote->orderNo) {
                    $awb = $provider->generateAwb($remote->orderNo);
                    $shipment->forceFill(['request' => ['awb_requested_at' => now()->toIso8601String(), 'awb_requested_for' => $remote->orderNo] + (array) $shipment->request, 'error' => null])->save();
                }
            }
        } elseif (data_get($shipment->request, 'awb_requested_at') === null) {
            // Generated once; after that only asked for (it can take a few minutes), by App\Jobs\FetchShipmentAwb.
            $awb = $provider->generateAwb($shipment->client_order_no);
            $shipment->forceFill(['request' => ['awb_requested_at' => now()->toIso8601String()] + (array) $shipment->request, 'error' => null])->save();
        } else {
            $found = $provider->awb($shipment->client_order_no);
            $awb = $found->awb;

            if ($found->orderId !== null && $shipment->order_id === null) {
                $shipment->forceFill(['order_id' => $found->orderId])->save();
            }
        }

        if ($awb !== null) {
            $this->awbIssued($shipment, $awb);

            return;
        }

        FetchShipmentAwb::dispatch($shipment->getKey(), $this->current->id())->delay(now()->addMinutes(FetchShipmentAwb::EVERY_MINUTES));
    }

    /** What placing a parcel sends: the agent's checked details kept at booking, the sender from the settings. */
    private function orderRequest(Shipment $shipment, CarrierAccount $account, Lead $lead): OrderRequest
    {
        $request = (array) $shipment->request;
        $parts = (array) $lead->shipping_address_parts;

        return new OrderRequest(
                $shipment->client_order_no, (string) $shipment->rate_code,
                [
                    'name' => (string) $account->setting('sender_name'), 'phone' => LocalPhone::number((string) $account->setting('sender_phone')),
                    'address' => (string) $account->setting('sender_address'), 'location_id' => (string) $account->setting('origin_id'), 'postal_code' => $this->originPostal($account),
                    'sub_district' => $this->originSubDistrict($account),
                ],
                [
                    'name' => trim($lead->name), 'phone' => LocalPhone::number($lead->phone), 'address' => trim((string) $lead->shipping_address),
                    'location_id' => (string) data_get($request, 'destination.id'), 'postal_code' => data_get($request, 'destination.postalCode') ?: ($parts['kode_pos'] ?? null),
                    'sub_district' => data_get($request, 'destination.subDistrict') ?: null, 'note' => array_key_exists('note', $request) ? $request['note'] : self::addressNote($lead),
                ],
                (int) $shipment->weight_grams, (string) ($request['description'] ?? ''), (int) ($request['item_value'] ?? 0),
                $shipment->is_cod, (int) $shipment->cod_amount, (int) $shipment->price, (bool) ($request['insurance'] ?? $account->setting('insurance', false)),
                (string) ($request['shipment_type'] ?? 'PICKUP'), $request['pickup_time'] ?? null, $request['dimensions'] ?? null, (array) ($request['rate'] ?? []),
            );
    }

    /**
     * The price check for exactly what the order sends (same places, weight, value, COD total, insurance,
     * dimensions, shipment type): asked again when Everpro refuses the rate's signature.
     */
    private function rateRequestFor(Shipment $shipment, CarrierAccount $account, Lead $lead): RateRequest
    {
        $order = $this->orderRequest($shipment, $account, $lead);

        return new RateRequest(
            (string) $account->setting('origin_id'), (string) data_get($shipment->request, 'destination.id'), $order->weightGrams, $order->itemValue, $order->cod,
            $order->insurance, $order->shipmentType, $order->dimensions,
            $order->shipper['postal_code'] ?? null, $order->receiver['postal_code'] ?? null, $order->shipper['sub_district'] ?? null, $order->receiver['sub_district'] ?? null,
            $order->cod ? $order->codAmount : null,
        );
    }

    /** Everpro's "Invalid sign key. Sign key generated from several fields below: ..." on placing an order. */
    public static function invalidSignKey(CarrierException $e): bool
    {
        return $e->kind === CarrierException::REJECTED && preg_match('/invalid\s*sign(ed)?[\s_]*key/i', (string) ($e->providerMessage ?? $e->getMessage())) === 1;
    }

    /**
     * Prompt BC, "Invalid sign key": the order call was refused, so Everpro made no order with it. Tried once per
     * parcel, and only when nothing of it is at Everpro (no order id, no Everpro number, no tracking number, and
     * no order of this buyer in Everpro's list since booking). The same courier service is priced again for
     * exactly what the order sends, its new rate (signature) is kept, and the order is sent once more. False
     * when any of that does not hold: the parcel then fails as before, with Everpro's words.
     */
    private function freshRateAfterSignKey(Shipment $shipment, CarrierProvider $provider, CarrierAccount $account, CarrierException $e): bool
    {
        if (! self::invalidSignKey($e) || $shipment->state !== Shipment::PENDING || filled($shipment->order_id) || filled($shipment->provider_order_no)
            || filled($shipment->awb) || data_get($shipment->request, 'sign_key_retry') !== null) {
            return false;
        }

        $lead = $shipment->lead;
        $before = (array) data_get($shipment->request, 'rate', []);
        $retry = ['at' => now()->toIso8601String(), 'price_before' => (int) $shipment->price,
            'rated_at' => data_get($shipment->request, 'rated_at'), 'provider_message' => mb_substr((string) ($e->providerMessage ?? $e->getMessage()), 0, 250)];

        // Marked before anything else is asked: whatever happens next, never a third call for this parcel.
        $shipment->forceFill(['request' => ['sign_key_retry' => $retry] + (array) $shipment->request])->save();

        try {
            if ($provider instanceof ListsOrders) {
                [$remote, $choices] = $this->remoteMatch($provider, $shipment);

                if ($remote !== null || $choices !== []) {
                    $this->signKeyNote($shipment, $retry + ['outcome' => 'order_found'], 'Ada order Everpro yang cocok dengan pembeli ini sejak kiriman dibuat, jadi order tidak dikirim ulang.');

                    return false;
                }
            }

            $rate = collect($provider->rates($this->rateRequestFor($shipment, $account, $lead)))
                ->first(fn (CarrierRate $r) => $r->code === (string) $shipment->rate_code && $r->name() === (string) $shipment->courier);
        } catch (CarrierException $again) {
            $this->signKeyNote($shipment, $retry + ['outcome' => 'check_failed'], 'Ongkir belum bisa diambil ulang: '.$again->getMessage());

            return false;
        }

        if ($rate === null) {
            $this->signKeyNote($shipment, $retry + ['outcome' => 'rate_gone'], 'Layanan '.$shipment->courier.' tidak ada lagi di ongkir terbaru.');

            return false;
        }

        $retry += ['outcome' => 'retried', 'price_after' => $rate->price,
            'changed' => array_values(array_keys(array_filter(Arr::except($rate->meta, ['signed_key']), fn ($v, $k) => ($before[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH)))];
        $shipment->forceFill(['price' => $rate->price, 'request' => ['rate' => $rate->meta, 'rated_at' => now()->toIso8601String(), 'sign_key_retry' => $retry] + (array) $shipment->request])->save();
        $rp = fn (int $v) => 'Rp'.number_format($v, 0, ',', '.');
        $this->signKeyNote($shipment, $retry, 'Ongkir '.$shipment->courier.' diambil ulang ('.$rp($rate->price)
            .($rate->price !== $retry['price_before'] ? ', sebelumnya '.$rp($retry['price_before']) : '').') dan order dikirim sekali lagi. Belum ada order Everpro untuk kiriman ini.');

        return true;
    }

    /** What happened after "Invalid sign key": on the lead, and as a warning with the facts (no buyer data) to find the cause. */
    private function signKeyNote(Shipment $shipment, array $retry, string $said): void
    {
        $shipment->forceFill(['request' => ['sign_key_retry' => $retry] + (array) $shipment->request])->save();
        $shipment->lead->activities()->create(['type' => 'note', 'body' => 'Everpro menolak tanda ongkir kiriman '.$shipment->client_order_no.' ("Invalid sign key"). '.$said]);
        Log::warning('Everpro invalid sign key', ['tenant' => $this->current->id(), 'shipment' => $shipment->getKey()] + Arr::except($retry, ['provider_message']));
    }

    /**
     * The provider's order for this parcel: by its own number once known, else the one order of the same buyer's
     * phone, way of paying and COD total placed since the parcel was booked that no other parcel has. Null when none
     * fits or when several fit equally well (see remoteMatch).
     */
    public function remoteOrder(ListsOrders $provider, Shipment $shipment): ?RemoteOrder
    {
        return $this->remoteMatch($provider, $shipment)[0];
    }

    /**
     * @return array{0: ?RemoteOrder, 1: list<RemoteOrder>} the order that fits, or null with the equally good
     *                                                      candidates a person has to choose from (empty when none fits)
     */
    public function remoteMatch(ListsOrders $provider, Shipment $shipment): array
    {
        if (filled($shipment->provider_order_no)) {
            return [$provider->findOrder($shipment->provider_order_no, 3), []];
        }

        $phone = self::phoneDigits($shipment->lead?->phone);
        $tz = 'Asia/Jakarta';
        $booked = CarbonImmutable::instance($shipment->created_at ?? now())->setTimezone($tz);
        $used = Shipment::query()->whereKeyNot($shipment->getKey())->whereNotNull('provider_order_no')->pluck('provider_order_no')->map(fn ($v) => strtoupper($v))->all();
        $words = fn (?string $v) => array_filter(preg_split('/[^a-z0-9]+/', mb_strtolower((string) $v)) ?: [], fn ($w) => mb_strlen($w) > 2);
        $score = fn (RemoteOrder $o) => count(array_intersect($words($o->packageDesc), $words(data_get($shipment->request, 'description')))) + count(array_intersect($words($o->courier), $words($shipment->courier)));
        // With a time: from 15 minutes before booking. A list that gives only a date is compared by day, since its
        // "midnight" is no real time: the day of booking up to two days later.
        $inTime = fn (RemoteOrder $o) => $o->orderedAt === null
            || ($o->timed ? $o->orderedAt->greaterThanOrEqualTo($booked->subMinutes(15)) && $o->orderedAt->lessThanOrEqualTo($booked->addDays(2))
                : $o->orderedAt->startOfDay()->greaterThanOrEqualTo($booked->startOfDay()) && $o->orderedAt->startOfDay()->lessThanOrEqualTo($booked->startOfDay()->addDays(2)));

        $fits = collect($provider->recentOrders(2))
            ->filter(fn (RemoteOrder $o) => $phone !== null && $o->receiverPhone === $phone && $o->cod === (bool) $shipment->is_cod
                && (! $shipment->is_cod || $o->totalCod === null || $o->totalCod === (int) $shipment->cod_amount)
                && $inTime($o)
                && ! in_array(strtoupper($o->orderNo), $used, true)
                && ($o->awb === null || ! Shipment::query()->whereKeyNot($shipment->getKey())->where('awb', $o->awb)->exists()))
            ->sortByDesc(fn (RemoteOrder $o) => [$score($o), $o->timed ? ($o->orderedAt?->getTimestamp() ?? 0) : 0])
            ->values();

        if ($fits->count() <= 1) {
            return [$fits->first(), []];
        }

        [$first, $second] = [$fits[0], $fits[1]];
        $apart = $first->timed && $second->timed && $first->orderedAt != $second->orderedAt;

        // Equally good and nothing tells them apart: never guessed.
        return $score($first) > $score($second) || $apart ? [$first, []] : [null, $fits->filter(fn (RemoteOrder $o) => $score($o) === $score($first))->values()->all()];
    }

    /** Several orders fit equally: stop waiting, keep the choices for "Coba lagi". */
    public function askWhichOrder(Shipment $shipment, array $candidates): void
    {
        $label = fn (RemoteOrder $o) => trim($o->orderNo.' · '.($o->courier ?: '-').' · '.($o->cod ? 'COD Rp'.number_format((int) $o->totalCod, 0, ',', '.') : 'transfer').' · '.($o->orderedAt?->format('d M') ?? '-').($o->awb ? ' · resi '.$o->awb : ''));
        $shipment->forceFill([
            'request' => ['order_candidates' => collect($candidates)->mapWithKeys(fn (RemoteOrder $o) => [$o->orderNo => $label($o)])->all()] + (array) $shipment->request,
            'error' => 'Ada '.count($candidates).' order Everpro yang sama-sama cocok ('.collect($candidates)->pluck('orderNo')->implode(', ').'). Tekan Coba lagi dan pilih yang benar.',
        ])->save();
    }

    /** Everpro's own order number (TRD…), which is not a tracking number. */
    public static function isProviderOrderNo(?string $value): bool
    {
        return (bool) preg_match('/^TRD\d{6,}$/i', trim((string) $value));
    }

    /** @var array<int, array{at: int, pages: int, orders: array<string, RemoteOrder>}> the provider's recent orders per agency, read once a minute or two */
    private array $orderLists = [];

    /** One order of the provider's own list by its number (one read of the list serves a whole import). */
    public function providerOrder(string $orderNo, int $pages = 20): ?RemoteOrder
    {
        return $this->orderList($pages)[strtoupper(trim($orderNo))] ?? null;
    }

    /** The order of the provider's own list with this tracking number (newest $pages pages; one read serves an import). */
    public function orderForAwb(string $awb, int $pages = 4): ?RemoteOrder
    {
        $awb = self::normalizeAwb($awb);

        return $awb === '' ? null : collect($this->orderList($pages))->first(fn (RemoteOrder $o) => $o->awb !== null && self::normalizeAwb($o->awb) === $awb);
    }

    /**
     * The provider's order behind a number typed or imported by hand (a tracking number, or Everpro's TRD… order
     * number), for its way of paying, COD total and courier. Never stops the link: a provider that keeps no order
     * list, or one that cannot be read now, is null with the reason.
     *
     * @return array{0: ?RemoteOrder, 1: ?string} the order, and why there is none when the list could not be read
     */
    public function linkedOrder(string $number, int $pages = 4): array
    {
        $number = self::normalizeAwb($number);

        try {
            return [self::isProviderOrderNo($number) ? $this->providerOrder($number) : $this->orderForAwb($number, $pages), null];
        } catch (CarrierException $e) {
            Log::warning('Everpro order list unreadable for a linked number', ['tenant' => $this->current->id(), 'kind' => $e->kind]);

            return [null, 'Data order '.config('carriers.labels.everpro', 'Everpro').' tidak bisa dibaca sekarang ('.$e->getMessage().'). Cara bayar diambil dari lead.'];
        }
    }

    /** @return array<string, RemoteOrder> by order number; a longer list read since serves a shorter one */
    private function orderList(int $pages): array
    {
        $provider = Carriers::for($this->current->get());

        if (! $provider instanceof ListsOrders) {
            return [];
        }

        $list = $this->orderLists[$this->current->id()] ?? null;

        if ($list === null || $list['at'] < now()->getTimestamp() - 120 || $list['pages'] < $pages) {
            $list = ['at' => now()->getTimestamp(), 'pages' => $pages, 'orders' => collect($provider->recentOrders($pages))->keyBy(fn (RemoteOrder $o) => strtoupper($o->orderNo))->all()];
            $this->orderLists[$this->current->id()] = $list;
        }

        return $list['orders'];
    }

    /**
     * A linked number that is really Everpro's order number (TRD…), swapped for that order's tracking number on the
     * parcel and the lead. Nothing is sent to the buyer. Returns what was done, or why not.
     */
    public function fixProviderOrderNo(Shipment $shipment, bool $apply = true): array
    {
        $no = (string) $shipment->awb;
        $remote = self::isProviderOrderNo($no) ? $this->providerOrder($no) : null;

        if ($remote === null || $remote->awb === null) {
            return ['ok' => false, 'order' => $no, 'awb' => null, 'reason' => $remote === null ? 'tidak ditemukan di daftar order Everpro' : 'resi belum terbit'];
        }

        if (($other = Shipment::query()->whereKeyNot($shipment->getKey())->where('awb', $remote->awb)->where('state', '!=', Shipment::CANCELLED)->first()) !== null) {
            return ['ok' => false, 'order' => $no, 'awb' => $remote->awb, 'reason' => 'resi sudah dipakai kiriman #'.$other->getKey()];
        }

        if ($apply) {
            DB::transaction(function () use ($shipment, $remote, $no) {
                // A number linked before the way of paying was kept takes the order's too (nothing is sent).
                $payment = data_get($shipment->request, 'payment_source') === null && (! $remote->cod || $remote->totalCod > 0)
                    ? ['is_cod' => $remote->cod, 'cod_amount' => $remote->cod ? $remote->totalCod : null,
                        'request' => ['payment_source' => LinkPayment::EVERPRO] + (array) $shipment->request] : [];
                $shipment->forceFill(array_filter([
                    'provider_order_no' => $remote->orderNo, 'awb' => $remote->awb, 'courier' => filled($remote->courier) ? $remote->courier : null,
                ]) + $payment + ['untrackable_at' => null, 'track_failures' => 0])->save();
                $lead = $shipment->lead;

                if ($lead !== null && strcasecmp((string) $lead->tracking_number, $no) === 0) {
                    $lead->forceFill(['tracking_number' => $remote->awb] + (filled($remote->courier) ? ['courier' => $remote->courier] : []))->save();
                }

                $lead?->activities()->create(['type' => 'note', 'body' => 'Nomor '.$no.' ternyata nomor order Everpro; resi diganti ke '.$remote->awb.' (tanpa pesan ke pembeli).']);
            });
        }

        return ['ok' => true, 'order' => $no, 'awb' => $remote->awb, 'reason' => null];
    }

    /** The provider's number and what it charges and pays out, onto the parcel. */
    public function keepRemote(Shipment $shipment, RemoteOrder $remote): void
    {
        $shipment->forceFill(array_filter([
            'provider_order_no' => $remote->orderNo, 'order_id' => $shipment->order_id ?? $remote->orderNo, 'price' => $remote->shipmentPrice, 'cod_fee' => $remote->codFee,
            'cod_disbursement' => $remote->codDisbursement, 'cashback' => $remote->cashback, 'label_url' => $remote->labelUrl,
        ], fn ($v) => $v !== null))->save();
    }

    /** 0812…, +62 812… and 812… as 62812… (null when not a phone number). */
    public static function phoneDigits(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        $digits = str_starts_with($digits, '0') ? '62'.substr($digits, 1) : (str_starts_with($digits, '8') ? '62'.$digits : $digits);

        return strlen($digits) >= 10 ? $digits : null;
    }

    /** No tracking number half an hour after asking: the agent is told, and "Coba lagi" asks again (never a new order). */
    public function awbLate(Shipment $shipment): void
    {
        $shipment->forceFill(['error' => 'Nomor resi belum terbit setelah '.(FetchShipmentAwb::TRIES * FetchShipmentAwb::EVERY_MINUTES).' menit. Cek di dashboard '.config('carriers.labels.'.$shipment->provider, 'penyedia').' atau tekan Coba lagi.'])->save();
        $this->notices->alertStaff($shipment, 'Nomor resi belum terbit', (string) $shipment->error);
    }

    /** A tracking number came (from placing the order or from the provider's callback). Runs once per parcel. */
    public function awbIssued(Shipment $shipment, string $awb): void
    {
        $awb = strtoupper(preg_replace('/\s+/', '', $awb));

        $first = DB::transaction(function () use ($shipment, $awb) {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->first();

            if ($locked->awb_notified_at !== null || $locked->state === Shipment::CANCELLED) {
                return false;
            }

            $locked->forceFill(['awb' => $awb, 'state' => Shipment::SHIPPED, 'error' => null, 'balance_wait_at' => null, 'awb_notified_at' => now(),
                'status' => ShipmentStatus::rank($locked->status) > 0 ? $locked->status : ShipmentStatus::AWB_CREATED])->save();
            $shipment->setRawAttributes($locked->getAttributes(), true);

            return true;
        });

        if (! $first) {
            return;
        }

        $lead = $shipment->lead;
        $lead->forceFill(['shipping_cost' => $lead->shipping_cost ?? $shipment->charged])->save();
        $this->addEvents($shipment, [new TrackEvent(now()->toIso8601String(), 'AWB', ShipmentStatus::AWB_CREATED, 'Resi '.$awb.' terbit ('.$shipment->courier.')')]);

        try {
            $shipment->forceFill(['label_url' => $this->provider()->label($awb)])->save();
        } catch (CarrierException $e) {
            // The label is fetched again when someone presses "Cetak label".
        }

        // Kept for the Pengiriman menu; tried again on the queue when the provider has no label yet.
        if ($shipment->printable()) {
            SaveShipmentLabel::dispatch($shipment->getKey(), (int) $shipment->tenant_id)->afterCommit();
        }

        // The existing tracking flow: number on the lead, WhatsApp to the buyer (once), lead to Dikemas & dikirim.
        $note = app(StageAutomation::class)->shipped($lead, $shipment->courier, $awb, $this->actor($shipment));
        $lead->activities()->create(['type' => 'note', 'body' => 'Resi '.$awb.' ('.$shipment->courier.') terbit otomatis. '.$note]);
        $this->clearFailedAttempts($lead, 'lead sudah mendapat resi '.$awb, $shipment);
    }

    /**
     * Prompt BC: refused attempts that never reached the provider (failed, no order_id, no provider_order_no, no
     * tracking number: Shipment::deletable()) leave the lists once they no longer matter, because the lead got
     * another resi (made again or linked) or the order was cancelled. Soft deleted like "Hapus", with one note on
     * the lead. A parcel with anything at the provider is never touched. Returns how many were taken off.
     */
    public function clearFailedAttempts(Lead $lead, string $why, ?Shipment $keep = null, ?User $actor = null): int
    {
        $stale = Shipment::query()->where('lead_id', $lead->getKey())->where('state', Shipment::FAILED)
            ->when($keep !== null, fn ($q) => $q->whereKeyNot($keep->getKey()))->orderBy('id')->get()
            ->filter(fn (Shipment $s) => self::staleAttempt($s))->values();

        if ($stale->isEmpty()) {
            return 0;
        }

        DB::transaction(function () use ($stale, $lead, $why, $actor) {
            foreach ($stale as $shipment) {
                ShipmentNotice::query()->where('shipment_id', $shipment->getKey())->where('state', ShipmentNotice::PENDING)
                    ->update(['state' => ShipmentNotice::SKIPPED, 'note' => 'Percobaan resi gagal disingkirkan', 'updated_at' => now()]);
                $shipment->forceFill(['deleted_by' => $actor?->getKey()])->save();
                $shipment->delete();
            }

            $lead->activities()->create(['user_id' => $actor?->getKey(), 'type' => 'note',
                'body' => 'Percobaan resi gagal '.$stale->pluck('client_order_no')->implode(', ').' disingkirkan dari daftar otomatis: '.$why.'.']);
        });

        return $stale->count();
    }

    /** A failed attempt with nothing at the provider (Shipment::deletable(), and only that kind of it). */
    public static function staleAttempt(Shipment $shipment): bool
    {
        return $shipment->state === Shipment::FAILED && blank($shipment->order_id) && blank($shipment->provider_order_no)
            && blank($shipment->awb) && ! $shipment->manual() && $shipment->deletable();
    }

    public function failed(Shipment $shipment, CarrierException $e): void
    {
        // Not the parcel's fault: it waits for the balance (no order made twice, no endless retries).
        if ($e->kind === CarrierException::BALANCE && ! $shipment->manual() && in_array($shipment->state, [Shipment::PENDING, Shipment::ORDERED], true)) {
            $this->waitForBalance($shipment, null, $e);

            return;
        }

        $shipment->forceFill(['state' => $shipment->order_id === null && $shipment->state === Shipment::PENDING ? Shipment::FAILED : $shipment->state, 'error' => Str::limit($e->getMessage(), 250, '')])->save();
        $shipment->lead->activities()->create(['type' => 'note', 'body' => 'Kiriman '.$shipment->client_order_no.' belum berhasil dibuat: '.$e->getMessage()]);

        if ($shipment->automatic) {
            $shipment->lead->forceFill(['auto_shipment_state' => AutoShipments::FAILED, 'auto_shipment_note' => Str::limit('Resi gagal dibuat otomatis: '.$e->getMessage(), 490, '')])->save();
        }

        $this->notices->alertStaff($shipment, $shipment->automatic ? 'Resi gagal dibuat' : 'Kiriman belum berhasil dibuat', $e->getMessage().($shipment->automatic ? ' Tidak dicoba ulang otomatis.' : ''));
    }

    // ---- Labels and cancelling -----------------------------------------------------------------------------

    public function label(Shipment $shipment): string
    {
        if (blank($shipment->awb)) {
            throw new CarrierException('Resi belum terbit, label belum bisa dicetak.');
        }

        $url = $this->provider()->label($shipment->awb);
        $shipment->forceFill(['label_url' => $url])->save();

        return $url;
    }

    public function cancel(Shipment $shipment, User $actor, string $reason = 'Dibatalkan toko'): void
    {
        if (! $shipment->cancellable()) {
            throw new CarrierException('Kiriman ini sudah diambil kurir atau sudah selesai, tidak bisa dibatalkan.');
        }

        // Held for balance before it was ordered: there is nothing at the provider to cancel.
        if ($shipment->state !== Shipment::PENDING) {
            $this->provider()->cancel($shipment->provider_order_no ?: $shipment->client_order_no, $reason);
        }

        $shipment->forceFill(['state' => Shipment::CANCELLED, 'status' => ShipmentStatus::CANCELLED, 'cancelled_at' => now(), 'final_at' => now(), 'balance_wait_at' => null])->save();
        $this->addEvents($shipment, [new TrackEvent(now()->toIso8601String(), 'CANCELED', ShipmentStatus::CANCELLED, 'Kiriman dibatalkan oleh '.$actor->name)]);
        $shipment->lead->activities()->create(['user_id' => $actor->getKey(), 'type' => 'note', 'body' => 'Kiriman '.($shipment->awb ?? $shipment->client_order_no).' dibatalkan: '.$reason]);
    }

    /**
     * "Hapus": takes a parcel that is no longer live at the provider off the lists (soft delete). Nothing is sent to
     * the provider. Messages about it still waiting are dropped, and the lead can get a new parcel.
     */
    public function delete(Shipment $shipment, User $actor): void
    {
        if (! $shipment->deletable()) {
            throw new CarrierException('Kiriman ini masih aktif di penyedia. Batalkan dulu sebelum menghapusnya.');
        }

        DB::transaction(function () use ($shipment, $actor) {
            ShipmentNotice::query()->where('shipment_id', $shipment->getKey())->where('state', ShipmentNotice::PENDING)
                ->update(['state' => ShipmentNotice::SKIPPED, 'note' => 'Kiriman dihapus', 'updated_at' => now()]);
            $shipment->forceFill(['deleted_by' => $actor->getKey()])->save();
            $shipment->delete();
            $shipment->lead?->activities()->create(['user_id' => $actor->getKey(), 'type' => 'note',
                'body' => 'Kiriman '.($shipment->awb ?: $shipment->client_order_no).' dihapus dari daftar oleh '.$actor->name.'.']);
        });
    }

    // ---- Tracking ------------------------------------------------------------------------------------------

    /** A provider callback for this agency: a tracking number, or a status. */
    public function callback(CallbackEvent $event): ?Shipment
    {
        $shipment = Shipment::query()
            ->where(fn ($q) => $q->when($event->clientOrderNo, fn ($q) => $q->where('client_order_no', $event->clientOrderNo)->orWhere('provider_order_no', $event->clientOrderNo))
                ->when($event->awb, fn ($q) => $q->orWhere('awb', strtoupper($event->awb))))
            ->latest('id')->first();

        if ($shipment === null) {
            Log::info('Shipping callback for an unknown parcel', ['tenant' => $this->current->id(), 'code' => $event->code]);

            return null;
        }

        if (filled($event->awb) && $shipment->awb_notified_at === null) {
            $this->awbIssued($shipment, $event->awb);
            $shipment->refresh();
        }

        if (filled($event->code)) {
            $this->apply($shipment, new TrackResult((string) ($shipment->awb ?? $event->awb), $event->status, $event->code, $event->reason, [
                new TrackEvent(now()->toIso8601String(), $event->code, $event->status, $event->description ?? ShipmentStatus::label($event->status ?? '').($event->reason ? ': '.$event->reason : '')),
            ]));
        }

        return $shipment;
    }

    /** Tracks one parcel now and applies what came back. */
    public function refresh(Shipment $shipment): Shipment
    {
        if (blank($shipment->awb)) {
            return $shipment;
        }

        $this->apply($shipment, $this->provider()->track($shipment->awb));

        return $shipment->refresh();
    }

    /** Applies a parcel's status: history kept, a later status moves the parcel on and tells the buyer once. */
    public function apply(Shipment $shipment, TrackResult $result): void
    {
        $this->addEvents($shipment, $result->events);
        $shipment->forceFill(['tracked_at' => now()])->save();

        if ($result->status === null) {
            if (filled($result->code)) {
                Log::info('Unknown parcel status', ['tenant' => $this->current->id(), 'shipment' => $shipment->getKey(), 'code' => $result->code]);
            }

            return;
        }

        $changed = DB::transaction(function () use ($shipment, $result) {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->first();

            if (! ShipmentStatus::advances($locked->status, $result->status) || $locked->state === Shipment::CANCELLED) {
                return false;
            }

            $locked->forceFill([
                'status' => $result->status, 'raw_status' => Str::limit((string) $result->code, 60, ''), 'status_reason' => $result->reason,
                'final_at' => in_array($result->status, ShipmentStatus::FINAL, true) ? now() : null,
                'state' => $result->status === ShipmentStatus::CANCELLED ? Shipment::CANCELLED : $locked->state,
            ])->save();
            $shipment->setRawAttributes($locked->getAttributes(), true);

            return true;
        });

        if (! $changed) {
            return;
        }

        $this->notices->statusChanged($shipment, $result->status, self::reachedAt($result));
    }

    /**
     * When the parcel reached the result's status: the first step of the newest run of history steps with that
     * status (a catch-up after a gap carries the whole journey; only the newest status is told, dated to when it
     * happened). Without such a step: the newest step, else now.
     */
    public static function reachedAt(TrackResult $result): Carbon
    {
        $reached = null;

        foreach ($result->events as $event) {
            if ($event->status === null) {
                continue;
            }

            if ($event->status === $result->status) {
                $reached ??= $event->at;
            } else {
                $reached = null;
            }
        }

        $at = $reached ?? $result->at;

        return $at !== null ? Carbon::parse($at)->min(now()) : now();
    }

    // ---- Tracking numbers made elsewhere --------------------------------------------------------------------

    /** "jne 0012 3456" => "JNE00123456". */
    public static function normalizeAwb(?string $awb): string
    {
        return strtoupper(preg_replace('/[\s.]+/', '', (string) $awb));
    }

    /** Why a typed tracking number cannot be one: 8 to 30 letters, digits or dashes, with at least four digits. */
    public static function awbProblem(string $awb): ?string
    {
        return preg_match('/^[A-Z0-9-]{8,30}$/', $awb) && preg_match_all('/\d/', $awb) >= 4 ? null : 'Format nomor resi tidak wajar (8-30 huruf/angka).';
    }

    /** The lead (other than $lead) this agency already gave the number to. */
    public static function awbOwner(string $awb, ?Lead $lead = null): ?Lead
    {
        $shipment = Shipment::query()->where(fn ($q) => $q->where('awb', $awb)->orWhere('provider_order_no', $awb))->where('state', '!=', Shipment::CANCELLED)
            ->when($lead, fn ($q) => $q->where('lead_id', '!=', $lead->getKey()))->with('lead')->first();

        return $shipment?->lead ?? Lead::query()->where('tracking_number', $awb)->when($lead, fn ($q) => $q->whereKeyNot($lead->getKey()))->first();
    }

    /**
     * Links a tracking number made outside JITU LEAD (e.g. in the provider's own app) to the lead: a parcel with
     * source "manual" and no order, the number on the lead, then one tracking call. What the parcel went through
     * before it was linked is history only: no message for it. Only later changes reach the buyer as usual.
     * A parcel already delivered closes the lead (Selesai) without any message, dated to the delivery so a
     * review follow-up whose time has passed is not sent.
     *
     * Way of paying, COD total and courier (LinkPayment): what the person gave, else the provider's order with that
     * number, else the lead. Never assumed: an unknown way of paying or courier stops the link, COD needs a total
     * above Rp0. The lead's own way of paying is never changed here; what was saved and where it came from is noted.
     *
     * @return array{0: Shipment, 1: string} the parcel, and what tracking said, for the agent
     */
    public function link(Lead $lead, string $awb, ?string $courier, ?User $actor = null, bool $notify = false, bool $closeDelivered = true, ?bool $cod = null, ?int $codAmount = null): array
    {
        $awb = self::normalizeAwb($awb);
        $courier = filled($courier) ? trim($courier) : null;

        if ($problem = self::awbProblem($awb)) {
            throw new CarrierException($problem);
        }

        $account = $this->account() ?? throw new CarrierException('Pengiriman otomatis belum diatur di Pengaturan & Alat > Pengaturan pengiriman.', CarrierException::AUTH);
        $orderNo = null;
        [$remote] = $this->linkedOrder($awb);

        if (self::isProviderOrderNo($awb)) {
            // Everpro's own order number, not a tracking number: swapped for the tracking number of that order.
            if ($remote?->awb === null) {
                throw new CarrierException($awb.' adalah nomor order Everpro, bukan nomor resi, dan '.($remote === null ? 'tidak ditemukan di daftar order Everpro.' : 'resinya belum terbit.').' Isi nomor resi (AWB) dari kurir.');
            }

            [$orderNo, $awb, $courier] = [$remote->orderNo, $remote->awb, filled($remote->courier) ? $remote->courier : $courier];
        }

        $everpro = LinkPayment::fromRemote($remote);
        $suggested = LinkPayment::suggest($lead, $everpro);
        $courier ??= $suggested['courier'] ?? throw new CarrierException('Kurir resi '.$awb.' belum diisi dan tidak ada di data order Everpro. Pilih kurirnya.');

        if ($cod === null) {
            $cod = $suggested['cod'] ?? throw new CarrierException('Cara bayar resi '.$awb.' belum diketahui (tidak ada di data order Everpro maupun di lead). Pilih COD atau Transfer.');
        }

        if ($cod) {
            $codAmount ??= $suggested['cod'] ? $suggested['total'] : null;
            $codAmount ??= ($everpro['total'] ?? null) ?? LinkPayment::leadTotal($lead);

            if ((int) $codAmount <= 0) {
                throw new CarrierException('Total COD resi '.$awb.' harus lebih dari Rp0. Isi total yang ditagih kurir.');
            }
        }

        $codAmount = $cod ? (int) $codAmount : null;
        $source = LinkPayment::source($lead, $everpro, $cod, $codAmount);
        $warnings = LinkPayment::warnings($lead, $everpro, $cod, $codAmount, $courier, $awb);
        $orderNo ??= $remote !== null && ! Shipment::query()->where('provider_order_no', $remote->orderNo)->exists() ? $remote->orderNo : null;

        $shipment = DB::transaction(function () use ($lead, $awb, $courier, $account, $actor, $orderNo, $cod, $codAmount, $source, $remote) {
            Lead::query()->whereKey($lead->getKey())->lockForUpdate()->first();

            if ($other = self::awbOwner($awb, $lead)) {
                throw new CarrierException('Resi '.$awb.' sudah dipakai lead lain ('.$other->name.').');
            }

            $open = Shipment::query()->where('lead_id', $lead->getKey())->whereIn('state', [Shipment::PENDING, Shipment::ORDERED, Shipment::SHIPPED])->latest('id')->first();

            if ($open !== null && $open->awb === $awb) {
                return null;
            }

            if ($open !== null) {
                throw new CarrierException('Lead ini sudah punya kiriman aktif'.($open->awb ? ' (resi '.$open->awb.')' : '').'. Batalkan dulu bila resinya berbeda.');
            }

            // Deleted parcels count too: an order number is never given out twice.
            $sequence = (int) Shipment::withTrashed()->where('lead_id', $lead->getKey())->max('sequence') + 1;

            return Shipment::query()->create([
                'lead_id' => $lead->getKey(), 'provider' => $account->provider, 'source' => Shipment::MANUAL, 'sequence' => $sequence,
                'client_order_no' => 'MAN-'.$this->current->id().'-'.$lead->getKey().'-'.$sequence, 'provider_order_no' => $orderNo, 'awb' => $awb, 'courier' => $courier,
                'state' => Shipment::SHIPPED, 'status' => ShipmentStatus::AWB_CREATED, 'awb_notified_at' => now(), 'linked_at' => now(),
                'is_cod' => $cod, 'cod_amount' => $codAmount, 'charged' => $lead->shipping_cost,
                // What the provider charges and pays out, when its order was found.
                'price' => $remote?->shipmentPrice, 'cod_fee' => $remote?->codFee, 'cod_disbursement' => $remote?->codDisbursement, 'cashback' => $remote?->cashback,
                'request' => array_filter(['by' => $actor?->getKey(), 'payment_source' => $source]),
            ]);
        });

        if ($shipment === null) {
            $existing = Shipment::latestFor($lead);

            return [$existing, 'Resi '.$awb.' sudah terhubung ke lead ini.'];
        }

        if ($notify) {
            // The usual tracking message (once) and the move to Dikemas & dikirim.
            $note = app(StageAutomation::class)->shipped($lead, $courier, $awb, $actor);
        } else {
            $lead->forceFill(['tracking_number' => $awb, 'courier' => $courier, 'shipped_at' => $lead->shipped_at ?? now()])->save();
            $note = 'Nomor resi disimpan tanpa pesan ke pembeli.';
        }

        $lead->activities()->create(['user_id' => $actor?->getKey(), 'type' => 'note', 'body' => 'Resi '.$awb.' ('.$courier.') dihubungkan'.($actor ? ' oleh '.$actor->name : '').'. '
            .'Cara bayar: '.LinkPayment::label($cod, $codAmount).' ('.LinkPayment::SOURCES[$source].'). '.$note
            .($warnings !== [] ? ' Peringatan: '.implode(' ', $warnings) : '')]);
        $this->clearFailedAttempts($lead, 'resi '.$awb.' dihubungkan', $shipment, $actor);
        $this->paymentCheckedByResi($lead, $actor, $cod, 'resi '.$awb.' yang dihubungkan');

        try {
            $result = $this->trackOnce($shipment);
        } catch (CarrierException $e) {
            return [$shipment->refresh(), 'Resi terhubung, tapi belum bisa dilacak sekarang: '.$e->getMessage()];
        }

        if ($result === null) {
            return [$shipment->refresh(), 'Resi terhubung, tapi resi belum dikenali '.Carriers::label($account->provider).'. Dicoba lagi saat pelacakan berikutnya.'];
        }

        $this->baseline($shipment, $result, $closeDelivered);

        return [$shipment->refresh(), 'Status sekarang: '.ShipmentStatus::label($shipment->status ?? ShipmentStatus::AWB_CREATED).'.'
            .($shipment->status === ShipmentStatus::DELIVERED && $lead->fresh()->stage?->type === StageType::Won ? ' Lead dipindah ke Selesai tanpa pesan.' : '')];
    }

    /**
     * An admin corrects how a linked parcel is paid. Only the parcel changes (no message, no stage, no event to
     * Meta, the lead's own way of paying stays); the change is noted on the lead.
     */
    public function correctPayment(Shipment $shipment, bool $cod, ?int $codAmount, ?User $actor = null): void
    {
        if (! $shipment->manual()) {
            throw new CarrierException('Hanya kiriman yang resinya dihubungkan manual yang bisa dikoreksi di sini.');
        }

        if ($cod && (int) $codAmount <= 0) {
            throw new CarrierException('Total COD harus lebih dari Rp0.');
        }

        $before = LinkPayment::label((bool) $shipment->is_cod, $shipment->cod_amount);
        $after = LinkPayment::label($cod, $cod ? (int) $codAmount : null);
        $shipment->forceFill(['is_cod' => $cod, 'cod_amount' => $cod ? (int) $codAmount : null,
            'request' => ['payment_source' => LinkPayment::PERSON, 'payment_corrected_by' => $actor?->getKey()] + (array) $shipment->request])->save();

        $shipment->lead?->activities()->create(['user_id' => $actor?->getKey(), 'type' => 'note',
            'body' => 'Cara bayar kiriman resi '.$shipment->awb.' dikoreksi'.($actor ? ' oleh '.$actor->name : '').': '.$before.' → '.$after.'. Tanpa pesan ke pembeli.']);
    }

    /**
     * What a parcel linked before its way of paying was kept should say, from the provider's order (by its number
     * or tracking number) or else the lead; null with the reason when neither tells. Nothing is saved here.
     *
     * @return array{cod: bool, total: ?int, courier: ?string, source: string, order: ?string}|array{reason: string}
     */
    public function linkedPaymentFor(Shipment $shipment, int $pages = 20): array
    {
        $lead = $shipment->lead;

        if ($lead === null) {
            return ['reason' => 'lead tidak ada'];
        }

        $remote = filled($shipment->provider_order_no) ? $this->providerOrder((string) $shipment->provider_order_no, $pages) : null;
        $remote ??= filled($shipment->awb) ? $this->orderForAwb((string) $shipment->awb, $pages) : null;
        $suggested = LinkPayment::suggest($lead, LinkPayment::fromRemote($remote));

        return match (true) {
            $suggested['cod'] === null => ['reason' => 'tidak ada di daftar order Everpro dan cara bayar lead kosong'],
            $suggested['cod'] && (int) $suggested['total'] <= 0 => ['reason' => 'COD tanpa total (Everpro maupun lead)'],
            default => ['cod' => $suggested['cod'], 'total' => $suggested['cod'] ? (int) $suggested['total'] : null,
                'courier' => $remote !== null && filled($remote->courier) ? $remote->courier : null, 'source' => $suggested['source'], 'order' => $remote?->orderNo],
        };
    }

    /** The scheduled tracking of a linked number: one call; three calls that do not know it stop the tracking. */
    public function trackLinked(Shipment $shipment): void
    {
        $result = $this->trackOnce($shipment);

        if ($result !== null) {
            $this->apply($shipment, $result);
        }
    }

    /**
     * One tracking call for a linked number. Null when the provider does not know it (counted; the third time the
     * parcel is marked untrackable and noted on the lead). Other failures are thrown and not counted.
     */
    private function trackOnce(Shipment $shipment): ?TrackResult
    {
        try {
            $result = $this->provider()->track((string) $shipment->awb);
        } catch (CarrierException $e) {
            if ($e->retryable() || $e->kind === CarrierException::AUTH || ! in_array($e->httpStatus, [400, 404, 422], true)) {
                throw $e;
            }

            $result = null;
        }

        if ($result !== null && ($result->status !== null || $result->events !== [])) {
            $shipment->forceFill(['track_failures' => 0])->save();

            return $result;
        }

        $failures = $shipment->track_failures + 1;
        $shipment->forceFill(['track_failures' => $failures, 'tracked_at' => now()] + ($failures >= Shipment::MAX_TRACK_FAILURES ? ['untrackable_at' => now()] : []))->save();

        if ($failures === Shipment::MAX_TRACK_FAILURES) {
            $shipment->lead->activities()->create(['type' => 'note', 'body' => 'Resi '.$shipment->awb.' tidak bisa dilacak: tidak dikenali '.Carriers::label($shipment->provider)
                .' setelah '.$failures.' kali dicoba (mungkin dibuat di luar akun ini). Pelacakan otomatis dihentikan; status kiriman perlu dicek manual.']);
        }

        return null;
    }

    /** The status a parcel already had when it was linked: stored as history, never told to the buyer. */
    private function baseline(Shipment $shipment, TrackResult $result, bool $closeDelivered): void
    {
        $this->addEvents($shipment, $result->events);
        $status = $result->status !== null && ShipmentStatus::rank($result->status) > ShipmentStatus::rank(ShipmentStatus::AWB_CREATED) ? $result->status : ShipmentStatus::AWB_CREATED;

        $shipment->forceFill([
            'status' => $status, 'raw_status' => Str::limit((string) $result->code, 60, ''), 'status_reason' => $result->reason, 'tracked_at' => now(),
            'final_at' => in_array($status, ShipmentStatus::FINAL, true) ? now() : null,
            'state' => $status === ShipmentStatus::CANCELLED ? Shipment::CANCELLED : $shipment->state,
        ])->save();

        if ($status === ShipmentStatus::DELIVERED && $closeDelivered) {
            $lead = $shipment->lead;

            if (app(StageAutomation::class)->parcelDelivered($lead) !== null) {
                // Dated to the delivery: follow-ups counted from Selesai whose time has passed are not sent.
                $deliveredAt = $result->at !== null ? Carbon::parse($result->at) : now();
                $lead->forceFill(['stage_entered_at' => $deliveredAt->min(now())->setTimezone(config('app.timezone'))])->save();
            }
        }
    }

    /** @param  list<TrackEvent>  $events */
    private function addEvents(Shipment $shipment, array $events): void
    {
        if ($events === []) {
            return;
        }

        $known = collect((array) $shipment->events);
        $seen = $known->map(fn ($e) => ($e['code'] ?? '').'|'.($e['description'] ?? ''))->all();

        foreach ($events as $event) {
            $key = ($event->code ?? '').'|'.$event->description;

            if (! in_array($key, $seen, true)) {
                $known->push($event->toArray());
                $seen[] = $key;
            }
        }

        $shipment->forceFill(['events' => $known->sortBy('at')->values()->take(-100)->values()->all()])->save();
    }

    private function actor(Shipment $shipment): ?User
    {
        $by = data_get($shipment->request, 'by');

        return $by ? User::query()->find($by) : null;
    }

    /** The parcels still on their way, for the scheduled tracking. */
    public static function unfinished()
    {
        return Shipment::query()->where('state', Shipment::SHIPPED)->whereNull('final_at')->whereNotNull('awb')->whereNull('untrackable_at');
    }
}
