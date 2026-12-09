<?php

namespace Tests\Feature;

use App\Actions\ProvisionTenant;
use App\Models\CustomerReview;
use App\Models\Lead;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Reviews\ReviewSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\StoreTestHelpers;
use Tests\TestCase;

/**
 * Prompt AW: the store looks like a professional marketplace, but every mark comes from real data (store settings,
 * product promos, stock); reviews show only when approved AND allowed by the buyer, with the buyer hidden, and the
 * review files are reachable only for those reviews.
 */
class StoreLookTest extends TestCase
{
    use RefreshDatabase, StoreTestHelpers;

    private Lead $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->setUpStore();
        config(['store.page_cache_seconds' => 0]);
        $this->buyer = $this->inShop(fn () => Lead::create(['name' => 'Sari Wulandari', 'phone' => '+6281234500001',
            'stage_id' => $this->stage($this->shop, 'Tanya produk')->getKey(), 'owner_id' => $this->adminOf($this->shop)->getKey()]));
    }

    private function review(array $attributes, ?Tenant $tenant = null): CustomerReview
    {
        return $this->inShop(fn () => CustomerReview::create($attributes + [
            'lead_id' => $this->buyer->getKey(), 'property_id' => $this->bag->getKey(), 'kind' => CustomerReview::QUOTE,
            'source' => 'upload', 'status' => CustomerReview::APPROVED, 'permission' => 'granted',
        ]), $tenant);
    }

    private function photo(array $attributes = []): CustomerReview
    {
        $image = imagecreatetruecolor(20, 20);
        ob_start();
        imagejpeg($image);
        $path = 'reviews/'.$this->shop->getKey().'/'.uniqid().'.jpg';
        Storage::disk('local')->put($path, (string) ob_get_clean());

        return $this->review($attributes + ['kind' => CustomerReview::PHOTO, 'path' => $path]);
    }

    private function reviewsOn(bool $on = true): void
    {
        ReviewSettings::set($this->shop->refresh(), 'reviews', $on);
    }

    public function test_the_home_page_has_the_shop_parts_and_only_true_perks(): void
    {
        $page = $this->storeGet('/')->assertOk()
            ->assertSee('Cari di Quicker', false)->assertSee('data-cart-count', false)
            ->assertSee('Beranda')->assertSee('Kategori')->assertSee('Keranjang')
            ->assertSee('Semua produk')->assertSee('Bisa COD')->assertSee('Transfer bank')
            ->assertSee('/kategori/tas', false)->assertSee('/kategori/kaos', false);
        $page->assertDontSee('Gratis ongkir')->assertDontSee('Promo ongkir')->assertDontSee('Produk pilihan');

        // A product marked for the home page, a free-shipping promo, and no COD in the store's settings.
        $this->inShop(function () {
            $this->bag->update(['store_featured' => true]);
            $this->shirt->update(['shipping_promos' => [['type' => 'free', 'area' => 'java_bali', 'min_quantity' => 1]]]);
            $this->store->update(['settings' => ['brand' => 'Quicker', 'cod' => false]]);
        });

        $this->storeGet('/')->assertSee('Produk pilihan')->assertSee('Gratis ongkir')->assertSee('Gratis ongkir Jawa-Bali')
            ->assertSee('Transfer bank')->assertDontSee('Bisa COD');
    }

    public function test_cards_show_discount_stock_and_shipping_marks_from_the_product_only(): void
    {
        $this->inShop(function () {
            $this->shirt->update(['stock' => 2, 'shipping_promos' => [['type' => 'discount', 'amount' => 10000, 'area' => 'all', 'min_quantity' => 1]]]);
            Property::create(['name' => 'Raket Habis', 'property_type' => 'Raket', 'price_from' => 300000, 'weight_grams' => 300, 'store_visible' => true, 'stock' => 0]);
        });

        $this->storeGet('/produk')->assertOk()
            ->assertSee('Rp249.000')->assertSee('-20%')           // Tas: 199.000 from 249.000
            ->assertSee('Promo ongkir')->assertSee('Stok menipis') // Kaos: 2 left with the default mark of 5
            ->assertSee('Stok habis');                             // Raket
    }

    public function test_nothing_is_made_up(): void
    {
        foreach (['/', '/produk', '/produk/tas-badminton', '/kategori'] as $path) {
            $html = strtolower($this->storeGet($path)->assertOk()->getContent());

            foreach (['terjual', 'rating', 'bintang', 'sedang melihat', 'resmi', 'original'] as $word) {
                $this->assertStringNotContainsString($word, $html, "{$path} says {$word}");
            }
        }
    }

    public function test_the_product_page_has_gallery_variants_buy_bar_and_a_whatsapp_question(): void
    {
        $this->inShop(function () {
            $this->bag->images()->create(['path' => 'products/a.jpg', 'thumb_path' => 'products/a-t.jpg', 'position' => 1]);
            $this->bag->images()->create(['path' => 'products/b.jpg', 'thumb_path' => 'products/b-t.jpg', 'position' => 2]);
            $this->black->update(['stock' => 0]);
            $this->store->update(['settings' => ['brand' => 'Quicker', 'whatsapp' => '081100000009']]);
        });

        $this->storeGet('/produk/tas-badminton')->assertOk()
            ->assertSee('data-gal', false)->assertSee('data-thumbs', false)->assertSee('1/2')
            ->assertSee('value="'.$this->black->id.'" disabled', false)->assertSee('Habis')
            ->assertSee('+ Keranjang')->assertSee('Beli sekarang')->assertSee('Pengiriman')->assertSee('Pembayaran')
            ->assertSee('/pengembalian', false)
            ->assertSee('https://wa.me/', false)->assertSee(rawurlencode('"Tas Badminton"'), false)
            ->assertDontSee('<nav class="bottom"', false);
    }

    public function test_a_product_without_photo_and_with_a_long_name_still_shows(): void
    {
        $name = 'Sepatu Lari Ringan Untuk Latihan Harian Dan Lomba Maraton Dengan Bantalan Empuk Ukuran Lengkap';
        $this->inShop(fn () => Property::create(['name' => $name, 'property_type' => 'Sepatu', 'price_from' => 450000, 'weight_grams' => 800, 'store_visible' => true]));

        $this->storeGet('/produk')->assertOk()->assertSee($name)->assertSee('class="none"', false);
        $this->storeGet('/produk/'.\Illuminate\Support\Str::slug($name))->assertOk()->assertSee($name)->assertSee('Beli sekarang');
    }

    public function test_categories_empty_search_cart_and_checkout_pages(): void
    {
        $this->storeGet('/kategori')->assertOk()->assertSee('Tas')->assertSee('Kaos')->assertSee('1 produk');
        $this->storeGet('/produk?q=zzz')->assertOk()->assertSee('Tidak ada hasil untuk')->assertSee('zzz');
        $this->storeGet('/keranjang')->assertOk()->assertSee('Keranjang masih kosong')->assertSee('class="sk"', false);
        $this->storeGet('/checkout')->assertOk()->assertSee('Alamat')->assertSee('Kurir')->assertSee('Pembayaran')
            ->assertSee('Total bayar')->assertSee('Buat pesanan');
    }

    public function test_only_approved_and_allowed_reviews_show_with_the_buyer_hidden(): void
    {
        $this->reviewsOn();
        $this->review(['quote' => 'Tasnya bagus sekali, jahitan rapi. WA saya 0812 3456 7890', 'variant' => 'Hitam']);
        $this->review(['quote' => 'Menunggu izin pembeli', 'permission' => 'requested']);
        $this->review(['quote' => 'Belum disetujui admin', 'status' => CustomerReview::CANDIDATE]);
        $this->review(['quote' => 'Izin dicabut', 'permission' => 'revoked']);
        $this->review(['quote' => 'Ulasan kaos', 'property_id' => $this->shirt->getKey()]);

        $page = $this->storeGet('/produk/tas-badminton')->assertOk()
            ->assertSee('Ulasan pembeli')->assertSee('Tasnya bagus sekali')->assertSee('S*** W***')->assertSee('(1)');
        $page->assertDontSee('Sari')->assertDontSee('Wulandari')->assertDontSee('0812 3456 7890')
            ->assertDontSee('Menunggu izin pembeli')->assertDontSee('Belum disetujui admin')->assertDontSee('Izin dicabut')->assertDontSee('Ulasan kaos');

        // With Review Pelanggan off, no review shows at all.
        $this->reviewsOn(false);
        $this->storeGet('/produk/tas-badminton')->assertOk()->assertDontSee('Tasnya bagus sekali')->assertDontSee('Ulasan pembeli');
    }

    public function test_without_reviews_the_section_is_not_shown(): void
    {
        $this->reviewsOn();
        $this->storeGet('/produk/tas-badminton')->assertOk()->assertDontSee('Ulasan pembeli');
    }

    public function test_a_review_file_opens_only_when_approved_and_allowed_and_its_product_is_on_the_store(): void
    {
        $this->reviewsOn();
        $ok = $this->photo();
        $waiting = $this->photo(['permission' => 'requested']);
        $declined = $this->photo(['permission' => 'declined']);
        $candidate = $this->photo(['status' => CustomerReview::CANDIDATE]);

        $this->storeGet('/produk/tas-badminton')->assertSee('/ulasan/'.$ok->id, false)
            ->assertDontSee('/ulasan/'.$waiting->id.'"', false)->assertDontSee('/ulasan/'.$declined->id.'"', false)->assertDontSee('/ulasan/'.$candidate->id.'"', false);

        $file = $this->storeGet('/ulasan/'.$ok->id)->assertOk();
        $this->assertSame('image/jpeg', $file->headers->get('Content-Type'));
        $this->assertStringContainsString('inline', (string) $file->headers->get('Content-Disposition'));

        foreach ([$waiting, $declined, $candidate] as $review) {
            $this->storeGet('/ulasan/'.$review->id)->assertNotFound();
            $this->storeGet('/ulasan/'.$review->id.'?unduh=1')->assertNotFound();
        }

        // The buyer takes the permission back: the file is gone from the store at once.
        $this->inShop(fn () => $ok->update(['permission' => 'revoked']));
        $this->storeGet('/ulasan/'.$ok->id)->assertNotFound();

        // A product taken off the store takes its reviews with it; the feature switched off closes every file.
        $other = $this->photo();
        $this->inShop(fn () => $this->bag->update(['store_visible' => false]));
        $this->storeGet('/ulasan/'.$other->id)->assertNotFound();
        $this->inShop(fn () => $this->bag->update(['store_visible' => true]));
        $this->storeGet('/ulasan/'.$other->id)->assertOk();
        $this->reviewsOn(false);
        $this->storeGet('/ulasan/'.$other->id)->assertNotFound();

        // Never on the app host.
        $this->get('http://localhost/_toko/ulasan/'.$other->id)->assertNotFound();
    }

    public function test_another_agencys_review_is_never_served_by_this_store(): void
    {
        $this->reviewsOn();
        $other = app(ProvisionTenant::class)('Toko Lain', 'toko-lain', User::factory()->create(), 'retail');
        ReviewSettings::set($other, 'reviews', true);
        $this->makeStore($other, 'lain');
        $product = $this->inShop(fn () => Property::create(['name' => 'Raket', 'price_from' => 1, 'weight_grams' => 1, 'store_visible' => true]), $other);
        $path = 'reviews/'.$other->getKey().'/x.jpg';
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagejpeg($image);
        Storage::disk('local')->put($path, (string) ob_get_clean());
        $review = $this->inShop(fn () => CustomerReview::create(['property_id' => $product->getKey(), 'kind' => CustomerReview::PHOTO, 'path' => $path,
            'source' => 'upload', 'status' => CustomerReview::APPROVED, 'permission' => 'granted']), $other);

        $this->storeGet('/ulasan/'.$review->id)->assertNotFound();
        $this->storeGet('/ulasan/'.$review->id, 'lain.toko.test')->assertOk();
    }

    public function test_a_new_permission_shows_on_the_cached_product_page(): void
    {
        config(['store.page_cache_seconds' => 600, 'cache.default' => 'array']);
        $this->reviewsOn();
        $review = $this->review(['quote' => 'Mantap, sesuai foto', 'permission' => 'requested']);

        $this->storeGet('/produk/tas-badminton')->assertDontSee('Mantap, sesuai foto');
        $this->inShop(fn () => $review->update(['permission' => 'granted']));
        $this->storeGet('/produk/tas-badminton')->assertSee('Mantap, sesuai foto');
        $this->inShop(fn () => $review->update(['permission' => 'revoked']));
        $this->storeGet('/produk/tas-badminton')->assertDontSee('Mantap, sesuai foto');
    }
}
