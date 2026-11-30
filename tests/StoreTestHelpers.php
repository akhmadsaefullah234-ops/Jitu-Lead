<?php

namespace Tests;

use App\Actions\ProvisionTenant;
use App\Models\ProductVariant;
use App\Models\Property;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use Illuminate\Testing\TestResponse;

/** Shared set-up of the online store tests (Prompt AA): a retail agency, its store and a few products. */
trait StoreTestHelpers
{
    protected Tenant $shop;

    protected Store $store;

    protected Property $bag;

    protected ProductVariant $black;

    protected ProductVariant $white;

    protected Property $shirt;

    protected function setUpStore(): void
    {
        config(['store.base_domain' => 'toko.test', 'app.url' => 'http://localhost']);
        $this->shop = app(ProvisionTenant::class)('Quicker Sport', 'quicker-sport', User::factory()->create(), 'retail');
        $this->store = $this->makeStore($this->shop, 'quicker', 'quicker.id');

        [$this->bag, $this->black, $this->white, $this->shirt] = $this->inShop(function () {
            $bag = Property::create(['name' => 'Tas Badminton', 'property_type' => 'Tas', 'price_from' => 199000, 'compare_price' => 249000, 'weight_grams' => 300, 'store_visible' => true]);
            $black = $bag->variants()->create(['name' => 'Hitam', 'stock' => 3, 'position' => 1]);
            $white = $bag->variants()->create(['name' => 'Putih', 'price' => 209000, 'stock' => null, 'position' => 2]);
            $shirt = Property::create(['name' => 'Kaos Lari', 'property_type' => 'Kaos', 'price_from' => 89000, 'weight_grams' => 300, 'store_visible' => true, 'stock' => 10]);

            return [$bag, $black, $white, $shirt];
        });
    }

    protected function makeStore(Tenant $tenant, string $subdomain, ?string $domain = null, bool $enabled = true): Store
    {
        return app(CurrentTenant::class)->run($tenant, function () use ($subdomain, $domain, $enabled) {
            $store = Store::create(['settings' => ['brand' => 'Quicker']]);
            $store->forceFill(['enabled' => $enabled, 'subdomain' => $subdomain, 'domain' => $domain])->save();

            return $store;
        });
    }

    protected function inShop(callable $fn, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->run($tenant ?? $this->shop, $fn);
    }

    protected function storeGet(string $path, string $host = 'quicker.toko.test'): TestResponse
    {
        return $this->get('http://'.$host.$path);
    }

    protected function storePost(string $path, array $body, string $host = 'quicker.toko.test', string $ip = '10.0.0.1'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('http://'.$host.$path, $body);
    }

    /** A checkout body as the checkout page's script sends it, with the page time 10 seconds ago. */
    protected function checkout(array $cart, array $overrides = []): array
    {
        $time = (string) (now()->getTimestamp() - 10);
        $sign = substr(hash_hmac('sha256', 'lead-form-stamp:'.$time, (string) config('app.key')), 0, 16);

        return array_replace_recursive([
            'k' => 'k-'.bin2hex(random_bytes(10)),
            'lf_ts' => $time.'.'.$sign,
            'cart' => $cart,
            'bayar' => 'transfer',
            'f' => [
                'nama' => 'Sari Dewi',
                'whatsapp' => '081234567890',
                'alamat' => ['street' => 'Jl. Mawar No. 5', 'rt_rw' => '001/002', 'kelurahan' => 'Cihapit', 'kecamatan' => 'Bandung Wetan', 'kota' => 'Bandung', 'provinsi' => 'Jawa Barat', 'kode_pos' => '40114'],
            ],
            'utm_source' => 'facebook', 'utm_campaign' => 'promo-tas',
        ], $overrides);
    }
}
