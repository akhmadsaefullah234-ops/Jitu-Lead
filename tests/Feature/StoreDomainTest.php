<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Store;
use App\Support\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\StoreTestHelpers;
use Tests\TestCase;

/** Toko online (Prompt AA): which host answers what, the switch, and tenant isolation. */
class StoreDomainTest extends TestCase
{
    use RefreshDatabase, StoreTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStore();
    }

    public function test_the_store_answers_on_its_subdomain_and_its_own_domain_with_and_without_www(): void
    {
        foreach (['quicker.toko.test', 'quicker.id', 'www.quicker.id'] as $host) {
            $this->storeGet('/', $host)->assertOk()->assertSee('Quicker')->assertSee('Tas Badminton');
        }

        $this->storeGet('/produk/tas-badminton')->assertOk()->assertSee('Rp199.000')->assertSee('Rp249.000')->assertSee('Hitam')->assertSee('Putih');
        $this->storeGet('/kategori/tas')->assertOk()->assertSee('Tas Badminton')->assertDontSee('Kaos Lari');
        $this->storeGet('/pengembalian')->assertOk()->assertSee('Pengembalian');
    }

    public function test_crm_admin_login_livewire_and_webhook_routes_do_not_exist_on_a_store_host(): void
    {
        foreach (['/app', '/app/login', '/admin', '/admin/login', '/login', '/livewire/update', '/webhooks/whatsapp/gateway/abc', '/capture/abc', '/p/quicker-sport/promo',
            '/f/quicker-sport/order', '/harga', '/up', '/_toko', '/_toko/produk'] as $path) {
            $this->storeGet($path)->assertNotFound();
        }

        $this->postJson('http://quicker.toko.test/webhooks/whatsapp/gateway/abc', [])->assertNotFound();
        $this->postJson('http://quicker.toko.test/livewire/update', [])->assertNotFound();
    }

    public function test_store_pages_never_answer_on_the_app_host(): void
    {
        $this->get('http://localhost/_toko')->assertNotFound();
        $this->get('http://localhost/_toko/produk/tas-badminton')->assertNotFound();
        $this->postJson('http://localhost/_toko/checkout', [])->assertNotFound();
        // The app itself is unchanged.
        $this->get('http://localhost/')->assertOk();
    }

    public function test_an_unknown_host_is_refused(): void
    {
        $this->get('http://evil.example.com/')->assertNotFound();
        $this->get('http://lain.toko.test/')->assertNotFound();
        $this->get('http://evil.example.com/app/login')->assertNotFound();
    }

    public function test_with_the_switch_off_no_store_route_answers_on_any_host(): void
    {
        $this->store->forceFill(['enabled' => false])->save();

        foreach (['/', '/produk', '/produk/tas-badminton', '/keranjang', '/checkout', '/tentang', '/wilayah'] as $path) {
            $this->storeGet($path)->assertNotFound();
            $this->storeGet($path, 'quicker.id')->assertNotFound();
        }

        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]]))->assertNotFound();
        $this->storePost('/keranjang/hitung', ['cart' => []])->assertNotFound();
        $this->assertDatabaseCount('store_orders', 0);
    }

    public function test_new_stores_start_switched_off(): void
    {
        $other = $this->makeTenant('toko-lain');
        $store = app(CurrentTenant::class)->run($other, fn () => Store::create([]));
        $this->assertFalse($store->fresh()->enabled);
    }

    public function test_a_suspended_agency_has_no_store(): void
    {
        $this->shop->update(['status' => 'suspended']);
        $this->storeGet('/')->assertNotFound();
    }

    public function test_one_store_never_shows_or_sells_another_agencys_products(): void
    {
        $other = $this->makeTenant('toko-lain');
        $this->makeStore($other, 'lain');
        $foreign = $this->inShop(fn () => Property::create(['name' => 'Raket Rahasia', 'price_from' => 500000, 'store_visible' => true]), $other);

        $this->storeGet('/produk')->assertOk()->assertDontSee('Raket Rahasia');
        $this->storeGet('/produk/raket-rahasia')->assertNotFound();
        $this->storeGet('/produk/raket-rahasia', 'lain.toko.test')->assertOk();

        $priced = $this->storePost('/keranjang/hitung', ['cart' => [['p' => $foreign->id, 'q' => 1]]])->assertOk()->json();
        $this->assertSame([], $priced['lines']);

        $this->storePost('/checkout', $this->checkout([['p' => $foreign->id, 'q' => 1]]))->assertStatus(422);
        $this->assertDatabaseCount('store_orders', 0);
    }

    public function test_hidden_products_are_not_on_the_store(): void
    {
        $this->inShop(fn () => $this->shirt->update(['store_visible' => false]));
        $this->storeGet('/produk')->assertDontSee('Kaos Lari');
        $this->storeGet('/produk/kaos-lari')->assertNotFound();
    }

    public function test_public_pages_are_cacheable_and_change_when_a_product_changes(): void
    {
        $first = $this->storeGet('/produk/tas-badminton')->assertOk();
        $this->assertStringContainsString('s-maxage=', (string) $first->headers->get('Cache-Control'));
        $this->assertStringContainsString('public', (string) $first->headers->get('Cache-Control'));

        $this->inShop(fn () => $this->bag->update(['price_from' => 179000]));
        $this->storeGet('/produk/tas-badminton')->assertSee('Rp179.000');

        $this->inShop(fn () => $this->black->update(['name' => 'Hitam Doff']));
        $this->storeGet('/produk/tas-badminton')->assertSee('Hitam Doff');

        // Cart and checkout are never cached.
        $this->assertStringContainsString('no-store', (string) $this->storeGet('/checkout')->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $this->storeGet('/keranjang')->headers->get('Cache-Control'));
    }
}
