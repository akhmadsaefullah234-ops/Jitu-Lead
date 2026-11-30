<?php

namespace Tests\Feature;

use App\Actions\MoveLeadToStage;
use App\Actions\RecordOrder;
use App\Models\ConversionEvent;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\PaymentAccount;
use App\Models\Shipment;
use App\Models\StockReservation;
use App\Models\StoreOrder;
use App\Models\TrackingSetting;
use App\Shipping\Carriers\ShipmentStatus;
use App\Store\CodConfirmation;
use App\Store\OutOfStock;
use App\Store\Stock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\StoreTestHelpers;
use Tests\TestCase;

/** Toko online (Prompt AA): totals worked out by the server, the CRM order, stock, cancel and return, repeat orders, one Purchase. */
class StoreCheckoutTest extends TestCase
{
    use RefreshDatabase, StoreTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStore();
        Http::fake(['*' => Http::response(['events_received' => 1])]);
    }

    private function order(): StoreOrder
    {
        return $this->inShop(fn () => StoreOrder::query()->latest('id')->firstOrFail());
    }

    private function lead(string $phone = '+6281234567890'): Lead
    {
        return $this->inShop(fn () => Lead::query()->where('phone', $phone)->firstOrFail());
    }

    private function buyer(array $attributes): Lead
    {
        return $this->inShop(fn () => Lead::create($attributes + ['name' => 'Pembeli', 'stage_id' => $this->stage($this->shop, 'Tanya produk')->id, 'owner_id' => $this->adminOf($this->shop)->id]));
    }

    public function test_prices_shipping_and_total_come_from_the_server_not_the_browser(): void
    {
        $body = $this->checkout([['p' => $this->bag->id, 'v' => $this->white->id, 'q' => 2]], [
            // Whatever a tampered browser sends about money is not read.
            'total' => 1, 'subtotal' => 1, 'ongkir' => 0, 'price' => 1,
        ]);
        $body['cart'][0]['price'] = 1;

        $this->storePost('/checkout', $body)->assertOk()->assertJson(['ok' => true]);
        $order = $this->order();

        // The white bag has its own price (209.000); shipping from the agency's zone table.
        $this->assertSame(418000, $order->subtotal);
        $this->assertGreaterThan(0, $order->shipping_cost);
        $this->assertSame($order->subtotal + $order->shipping_cost, $order->total);
        $this->assertSame(209000, $order->items[0]['price']);

        $lead = $this->lead();
        $this->assertSame($order->total, (int) $lead->deal_value, 'RecordOrder priced the same total');
        $this->assertSame('transfer', $lead->payment_type);
        $this->assertSame('Toko', $lead->source->name);
        $this->assertSame(['utm_source' => 'facebook', 'utm_campaign' => 'promo-tas'], $lead->custom_fields['kampanye']);
        $this->assertSame('Menunggu pembayaran', $lead->stage->name);
        $this->assertSame(['utm_source' => 'facebook', 'utm_campaign' => 'promo-tas'], $order->campaign);
    }

    public function test_the_free_shipping_rule_of_the_product_applies(): void
    {
        $this->inShop(fn () => $this->shirt->update(['shipping_promos' => [['type' => 'free', 'area' => 'all', 'min_quantity' => 1]]]));

        $options = $this->storePost('/checkout/ongkir', ['cart' => [['p' => $this->shirt->id, 'q' => 1]], 'alamat' => ['kota' => 'Bandung', 'provinsi' => 'Jawa Barat', 'kecamatan' => 'Bandung Wetan']])
            ->assertOk()->json('options');
        $this->assertNotEmpty($options);
        $this->assertSame(0, $options[0]['ongkir']);
        $this->assertSame('Gratis', $options[0]['ongkir_text']);

        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]]))->assertOk();
        $this->assertSame([0, 89000], [$this->order()->shipping_cost, $this->order()->total]);
    }

    public function test_transfer_gets_the_payment_instruction_with_the_unique_code(): void
    {
        $this->inShop(function () {
            PaymentAccount::create(['bank_name' => 'BCA', 'account_number' => '1234567890', 'account_holder' => 'Quicker Sport', 'active' => true]);
            $this->shop->update(['payment_settings' => ['kode_unik' => true, 'template_instruksi_bayar' => "Total {total}\n{rekening}"]]);
        });

        $url = $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]]))->assertOk()->json('url');
        $order = $this->order();
        $this->assertNotNull($order->unique_code);
        $this->assertSame($order->total + $order->unique_code, $order->payment_amount);
        $this->assertSame((int) $this->lead()->payment_amount, $order->payment_amount);

        $page = $this->storeGet($url)->assertOk()->assertSee($order->number)->assertSee('1234567890')->assertSee('Rp'.number_format($order->payment_amount, 0, ',', '.'));
        // Never the buyer's address or number on the order page.
        $page->assertDontSee('Jl. Mawar')->assertDontSee('081234567890')->assertDontSee('6281234567890');
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
    }

    public function test_the_same_buyer_is_the_same_lead_and_an_open_order_is_never_overwritten(): void
    {
        $existing = $this->buyer(['name' => 'Sari', 'phone' => '+6281234567890']);

        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]]))->assertOk();
        $this->assertSame(1, $this->inShop(fn () => Lead::query()->count()));
        $this->assertSame($existing->id, $this->order()->lead_id);
        $first = $this->lead()->only(['order_items', 'deal_value', 'shipping_address']);

        // A second, different order while the first is still waiting for payment: kept for CS, the first stays.
        $this->storePost('/checkout', $this->checkout([['p' => $this->bag->id, 'v' => $this->white->id, 'q' => 1]]))->assertOk();
        $this->assertSame(StoreOrder::REVIEW, $this->order()->status);
        $this->assertSame($first, $this->lead()->only(['order_items', 'deal_value', 'shipping_address']));
        $this->assertSame(1, $this->inShop(fn () => $this->lead()->activities()->where('type', 'order_recorded')->count()));

        // The very same order again (another tab): no new order, the first one is shown.
        $again = $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]]))->assertOk()->json();
        $this->assertTrue($again['duplicate']);
        $this->assertSame(2, $this->inShop(fn () => StoreOrder::query()->count()));
    }

    public function test_a_double_submit_of_one_checkout_makes_one_order(): void
    {
        $body = $this->checkout([['p' => $this->shirt->id, 'q' => 1]]);
        $first = $this->storePost('/checkout', $body)->assertOk()->json('url');
        $second = $this->storePost('/checkout', $body)->assertOk()->json('url');

        $this->assertSame($first, $second);
        $this->assertSame(1, $this->inShop(fn () => StoreOrder::query()->count()));
        $this->assertSame(9, $this->shirt->fresh()->stock);
    }

    public function test_a_buyer_whose_order_shipped_orders_again_and_the_shipped_order_is_kept(): void
    {
        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]]))->assertOk();
        $lead = $this->lead();
        $this->inShop(fn () => Shipment::create(['lead_id' => $lead->id, 'provider' => 'manual', 'client_order_no' => 'X-1', 'awb' => 'JNE123', 'courier' => 'JNE REG', 'state' => Shipment::ORDERED, 'status' => ShipmentStatus::IN_TRANSIT]));

        $this->storePost('/checkout', $this->checkout([['p' => $this->bag->id, 'v' => $this->black->id, 'q' => 1]]))->assertOk();
        $this->assertSame(StoreOrder::RECORDED, $this->order()->status);
        $this->assertSame(2, $this->inShop(fn () => $lead->activities()->where('type', 'order_recorded')->count()));
        $this->assertSame('JNE123', $this->inShop(fn () => Shipment::query()->where('lead_id', $lead->id)->value('awb')), 'the shipped parcel is untouched');
        $this->assertSame(9, $this->shirt->fresh()->stock, 'the shipped order keeps its stock');
        $this->assertSame(2, $this->black->fresh()->stock);
    }

    public function test_stock_goes_down_on_order_and_out_of_stock_cannot_be_bought(): void
    {
        $this->storePost('/checkout', $this->checkout([['p' => $this->bag->id, 'v' => $this->black->id, 'q' => 3]]))->assertOk();
        $this->assertSame(0, $this->black->fresh()->stock);
        $this->assertSame(10, $this->shirt->fresh()->stock);

        $this->storeGet('/produk/tas-badminton')->assertOk()->assertSee('value="'.$this->black->id.'" disabled', false);
        $priced = $this->storePost('/keranjang/hitung', ['cart' => [['p' => $this->bag->id, 'v' => $this->black->id, 'q' => 1]]])->json();
        $this->assertSame(['Stok Tas Badminton Hitam habis.'], $priced['errors']);

        $this->storePost('/checkout', $this->checkout([['p' => $this->bag->id, 'v' => $this->black->id, 'q' => 1]], ['f' => ['whatsapp' => '081299990000']]))
            ->assertStatus(422)->assertJsonPath('errors.cart.0', 'Stok Tas Badminton Hitam habis.');
        $this->assertSame(1, $this->inShop(fn () => StoreOrder::query()->count()));

        // A variant without a stock number stays unlimited.
        $this->storePost('/checkout', $this->checkout([['p' => $this->bag->id, 'v' => $this->white->id, 'q' => 50]], ['f' => ['whatsapp' => '081299990001']]))->assertOk();
        $this->assertNull($this->white->fresh()->stock);
    }

    public function test_two_orders_for_the_last_unit_never_both_get_it(): void
    {
        $this->inShop(fn () => $this->black->update(['stock' => 1]));
        $stock = app(Stock::class);
        $line = [['property_id' => $this->bag->id, 'variant_id' => $this->black->id, 'quantity' => 1]];

        // Both buyers saw "1 left"; the conditional update lets only one take it.
        $won = $this->inShop(fn () => $stock->take($line, null, null, 'store'));
        $this->assertNotNull($won);

        $this->expectException(OutOfStock::class);

        try {
            $this->inShop(fn () => $stock->take($line, null, null, 'store'));
        } finally {
            $this->assertSame(0, $this->black->fresh()->stock);
            $this->assertSame(1, $this->inShop(fn () => StockReservation::query()->count()), 'the refused order left no reservation');
        }
    }

    public function test_cancel_before_shipping_returns_the_stock_and_a_return_only_after_cs_marks_it_received(): void
    {
        $this->storePost('/checkout', $this->checkout([['p' => $this->bag->id, 'v' => $this->black->id, 'q' => 2]]))->assertOk();
        $lead = $this->lead();
        $admin = $this->adminOf($this->shop);
        $cancelled = $this->stage($this->shop, 'Batal');

        $this->inShop(fn () => app(MoveLeadToStage::class)($lead, $cancelled, $admin, ['lost_reason_id' => LostReason::query()->value('id')]));
        $this->assertSame(3, $this->black->fresh()->stock);
        $this->assertSame(StoreOrder::CANCELLED, $this->order()->status);

        // Another order that ships, then comes back.
        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 2]], ['f' => ['whatsapp' => '081277770000']]))->assertOk();
        $lead2 = $this->lead('+6281277770000');
        $this->inShop(fn () => Shipment::create(['lead_id' => $lead2->id, 'provider' => 'manual', 'client_order_no' => 'X-2', 'awb' => 'JNE999', 'courier' => 'JNE REG', 'state' => Shipment::ORDERED, 'status' => ShipmentStatus::RETURNING]));
        $this->assertSame(8, $this->shirt->fresh()->stock);

        $this->inShop(fn () => app(MoveLeadToStage::class)($lead2->fresh(), $cancelled, $admin, ['lost_reason_id' => LostReason::query()->value('id')]));
        $this->assertSame(8, $this->shirt->fresh()->stock, 'a parcel on its way back is not stock yet');

        $this->assertSame(1, $this->inShop(fn () => app(Stock::class)->returnReceived($lead2->fresh(), $admin)));
        $this->assertSame(10, $this->shirt->fresh()->stock);
        $this->assertSame(0, $this->inShop(fn () => app(Stock::class)->returnReceived($lead2->fresh(), $admin)), 'marked twice gives back once');
        $this->assertSame(10, $this->shirt->fresh()->stock);
    }

    public function test_chat_orders_of_the_same_product_count_against_the_same_stock(): void
    {
        $lead = $this->buyer(['phone' => '+6281355550000']);
        $admin = $this->adminOf($this->shop);
        $order = ['items' => [['product_id' => $this->bag->id, 'varian' => 'hitam', 'jumlah' => 2]], 'alamat' => 'Jl. Kenanga No. 3 RT 01/02, Cihapit', 'kecamatan' => 'Bandung Wetan',
            'kota' => 'Bandung', 'provinsi' => 'Jawa Barat', 'pembayaran' => 'transfer'];

        $this->assertSame('tercatat', $this->inShop(fn () => app(RecordOrder::class)($lead, $order, $admin))['status']);
        $this->assertSame(1, $this->black->fresh()->stock);

        // The same order confirmed again takes nothing more.
        $this->inShop(fn () => app(RecordOrder::class)($lead->fresh(), $order, $admin));
        $this->assertSame(1, $this->black->fresh()->stock);

        // Changed before it ships (3 instead of 2): the old lines go back, the new ones are taken, and 3 > what is left.
        $result = $this->inShop(fn () => app(RecordOrder::class)($lead->fresh(), ['items' => [['product_id' => $this->bag->id, 'varian' => 'Hitam', 'jumlah' => 4]]] + $order, $admin));
        $this->assertSame(RecordOrder::OUT_OF_STOCK, $result['status']);
        $this->assertSame(1, $this->black->fresh()->stock, 'a refused change keeps the order it replaces');

        $this->assertSame('tercatat', $this->inShop(fn () => app(RecordOrder::class)($lead->fresh(), ['items' => [['product_id' => $this->bag->id, 'varian' => 'Hitam', 'jumlah' => 3]]] + $order, $admin))['status']);
        $this->assertSame(0, $this->black->fresh()->stock);
    }

    public function test_one_store_order_is_one_purchase(): void
    {
        $this->inShop(fn () => TrackingSetting::create([
            'meta_pixel_id' => '1234567890', 'credentials' => ['meta_capi_token' => 'meta-secret'],
            'pipeline_events' => ['enabled' => true, 'hot' => null, 'stages' => [$this->stage($this->shop, 'Menunggu pembayaran')->getKey() => 'Purchase']],
        ]));

        $body = $this->checkout([['p' => $this->shirt->id, 'q' => 1]]);
        $this->storePost('/checkout', $body)->assertOk();
        $this->storePost('/checkout', $body)->assertOk();
        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]]))->assertOk();

        $purchases = $this->inShop(fn () => ConversionEvent::query()->where('event_name', 'Purchase')->pluck('event_id')->all());
        $this->assertCount(1, $purchases);
        $this->assertMatchesRegularExpression('/^lead-\d+-Purchase-\d+$/', $purchases[0]);
    }

    public function test_cod_waits_for_the_buyers_ok_on_whatsapp(): void
    {
        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]], ['bayar' => 'cod']))->assertOk();
        $order = $this->order();
        $lead = $this->lead();

        $this->assertSame(StoreOrder::COD_CHECK, $order->status);
        $this->assertSame('Order masuk', $lead->stage->name, 'not packed before the OK');
        $this->assertSame(9, $this->shirt->fresh()->stock, 'stock held while waiting');
        $this->storeGet('/pesanan/'.$order->token)->assertSee('Balas', false)->assertSee('OK');

        // A second COD order from the same number while the first waits is refused.
        $this->storePost('/checkout', $this->checkout([['p' => $this->bag->id, 'v' => $this->white->id, 'q' => 1]], ['bayar' => 'cod']))->assertStatus(422)->assertJsonStructure(['errors' => ['bayar']]);

        // The OK arrives.
        $this->inShop(fn () => app(CodConfirmation::class)->confirm($order->fresh(), null, 'uji'));
        $this->assertSame(StoreOrder::RECORDED, $order->fresh()->status);
        $this->assertSame('Dikemas & dikirim', $this->lead()->stage->name);
        $this->assertSame('cod', $this->lead()->payment_type);
        $this->assertSame(9, $this->shirt->fresh()->stock, 'the OK takes nothing more');
    }

    public function test_cod_has_a_highest_total_when_the_agency_sets_one(): void
    {
        $this->inShop(fn () => $this->store->update(['settings' => ['brand' => 'Quicker', 'cod_max_total' => 100000]]));
        $this->storePost('/checkout', $this->checkout([['p' => $this->bag->id, 'v' => $this->black->id, 'q' => 1]], ['bayar' => 'cod']))->assertStatus(422)->assertJsonStructure(['errors' => ['bayar']]);
        $this->assertSame(3, $this->black->fresh()->stock);
    }

    public function test_robots_and_floods_are_refused(): void
    {
        // The trap filled and sent at once.
        $body = $this->checkout([['p' => $this->shirt->id, 'q' => 1]]);
        $body['lf_ts'] = now()->getTimestamp().'.'.substr(hash_hmac('sha256', 'lead-form-stamp:'.now()->getTimestamp(), (string) config('app.key')), 0, 16);
        $body['lf_hp_abcdefgh'] = 'spam';
        $this->storePost('/checkout', $body)->assertStatus(422);

        // No page time at all (not sent from the checkout page).
        $this->storePost('/checkout', array_diff_key($this->checkout([['p' => $this->shirt->id, 'q' => 1]]), ['lf_ts' => 1]))->assertStatus(422);
        $this->assertSame(0, $this->inShop(fn () => StoreOrder::query()->count()));

        // Orders per number per day.
        config(['store.limits.orders_per_phone_per_day' => 2, 'store.limits.checkout_per_minute' => 100]);
        $this->inShop(fn () => $this->shirt->update(['stock' => null]));
        foreach ([1, 2] as $i) {
            $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => $i]]))->assertOk();
            $this->inShop(fn () => StoreOrder::query()->latest('id')->first()->lead->update(['stage_id' => $this->stage($this->shop, 'Selesai')->id]));
        }
        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 3]]))->assertStatus(422)->assertJsonStructure(['errors' => ['bayar']]);
    }

    public function test_the_checkout_is_rate_limited(): void
    {
        config(['store.limits.checkout_per_minute' => 2]);

        foreach ([1, 2] as $i) {
            $this->storePost('/checkout', ['k' => 'x'])->assertStatus(422);
        }
        $this->storePost('/checkout', ['k' => 'x'])->assertStatus(429);
    }

    public function test_an_address_without_rt_rw_needs_a_house_number_or_landmark(): void
    {
        $body = $this->checkout([['p' => $this->shirt->id, 'q' => 1]]);
        $body['f']['alamat'] = ['street' => 'Jl. Desa', 'dusun' => 'Krajan', 'kecamatan' => 'Bandung Wetan', 'kota' => 'Bandung', 'provinsi' => 'Jawa Barat'];

        $this->storePost('/checkout', $body)->assertStatus(422);
        $this->assertSame(0, $this->inShop(fn () => StoreOrder::query()->count()));

        $body['f']['alamat']['landmark'] = 'Dekat masjid';
        $this->storePost('/checkout', $body)->assertOk();
    }

    public function test_nothing_about_a_buyer_is_shown_from_a_phone_number(): void
    {
        $this->buyer(['name' => 'Rahasia Budi', 'phone' => '+6281234567890', 'shipping_address' => 'Jl. Rahasia No. 9']);

        foreach (['/checkout', '/keranjang'] as $path) {
            $this->storeGet($path.'?whatsapp=081234567890')->assertOk()->assertDontSee('Rahasia');
        }

        $priced = $this->storePost('/checkout/ongkir', ['cart' => [['p' => $this->shirt->id, 'q' => 1]], 'alamat' => ['kota' => 'Bandung'], 'f' => ['whatsapp' => '081234567890']])->getContent();
        $this->assertStringNotContainsString('Rahasia', $priced);

        $placed = $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]], ['f' => ['nama' => 'Orang Lain']]))->assertOk();
        $this->assertStringNotContainsString('Rahasia', $placed->getContent());
        $this->storeGet($placed->json('url'))->assertDontSee('Rahasia')->assertDontSee('Orang Lain');
    }

    public function test_the_ref_code_is_kept_for_later(): void
    {
        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]], ['ref' => 'AFF-12']))->assertOk();
        $this->assertSame('AFF-12', $this->order()->ref);
    }
}
