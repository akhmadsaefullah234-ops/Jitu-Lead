<?php

use App\Http\Controllers\Public\RegionController;
use App\Http\Controllers\Store\CheckoutController;
use App\Http\Controllers\Store\StorefrontController;
use App\Store\StoreSettings;
use Illuminate\Support\Facades\Route;

// Toko online (Prompt AA). Reached only through a store host: App\Http\Middleware\StoreHostGate rewrites
// https://toko.example/produk/x to /_toko/produk/x, and refuses /_toko on every app host. No session or cookies.
Route::middleware(['store', 'throttle:store-pages'])->group(function () {
    Route::get('/', [StorefrontController::class, 'home'])->name('store.home');
    Route::get('produk', [StorefrontController::class, 'products'])->name('store.products');
    Route::get('produk/{slug}', [StorefrontController::class, 'product'])->where('slug', '[a-z0-9-]{1,120}')->name('store.product');
    Route::get('kategori', [StorefrontController::class, 'categories'])->name('store.categories');
    Route::get('kategori/{slug}', [StorefrontController::class, 'category'])->where('slug', '[a-z0-9-]{1,80}')->name('store.category');
    Route::get('{page}', [StorefrontController::class, 'page'])->whereIn('page', array_keys(StoreSettings::PAGES))->name('store.page');
    // Prompt AW: the picture or video of an approved review its buyer allowed; anything else is 404.
    Route::get('ulasan/{review}', [StorefrontController::class, 'reviewFile'])->whereNumber('review')->name('store.review');
    Route::get('keranjang', [CheckoutController::class, 'cart'])->name('store.cart');
    Route::get('checkout', [CheckoutController::class, 'checkout'])->name('store.checkout');
    Route::get('pesanan/{token}', [CheckoutController::class, 'order'])->where('token', '[A-Za-z0-9]{40}')->name('store.order');

    Route::get('wilayah/semua-kota', [RegionController::class, 'cities'])->name('store.regions.cities');
    Route::get('wilayah/{code?}', [RegionController::class, 'children'])->where('code', '\d{2}(\.\d{2}){0,2}')->name('store.regions');
});

Route::middleware(['store', 'throttle:store-cart'])->group(function () {
    Route::post('keranjang/hitung', [CheckoutController::class, 'price'])->name('store.cart.price');
    Route::post('checkout/ongkir', [CheckoutController::class, 'shipping'])->name('store.shipping');
});

Route::post('checkout', [CheckoutController::class, 'place'])->middleware(['store', 'throttle:store-checkout'])->name('store.place');
