<?php

use App\Http\Controllers\Public\RegionController;
use App\Http\Controllers\Store\AccountController;
use App\Http\Controllers\Store\AffiliateController;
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

// Prompt AX: optional customer accounts (WhatsApp number + one-time code). Never cached, never needed to order. Only
// these pages, the checkout and the order page read the account cookie; only signing in and out set it.
Route::middleware(['store', 'throttle:store-pages'])->group(function () {
    Route::get('masuk', [AccountController::class, 'login'])->name('store.login');
    Route::get('masuk/kode/{token}', [AccountController::class, 'codeForm'])->where('token', '[A-Za-z0-9]{40}')->name('store.login.code');
    Route::get('akun', [AccountController::class, 'account'])->name('store.account');
    Route::get('akun/alamat', [AccountController::class, 'addresses'])->name('store.account.addresses');
    Route::get('akun/alamat/baru', [AccountController::class, 'addressForm'])->name('store.account.address.new');
    Route::get('akun/alamat/{address}', [AccountController::class, 'addressForm'])->whereNumber('address')->name('store.account.address');
    Route::get('akun/pesanan', [AccountController::class, 'orders'])->name('store.account.orders');
    Route::get('akun/hapus', [AccountController::class, 'deleteForm'])->name('store.account.delete');
});

Route::middleware(['store', 'throttle:store-login'])->group(function () {
    Route::post('masuk', [AccountController::class, 'sendCode'])->name('store.login.send');
    Route::post('masuk/kode/{token}', [AccountController::class, 'verify'])->where('token', '[A-Za-z0-9]{40}')->name('store.login.verify');
});

Route::middleware(['store', 'throttle:store-cart'])->group(function () {
    Route::post('keluar', [AccountController::class, 'logout'])->name('store.logout');
    Route::post('akun', [AccountController::class, 'update'])->name('store.account.update');
    Route::post('akun/alamat', [AccountController::class, 'storeAddress'])->name('store.account.address.store');
    Route::post('akun/alamat/{address}', [AccountController::class, 'updateAddress'])->whereNumber('address')->name('store.account.address.update');
    Route::post('akun/alamat/{address}/utama', [AccountController::class, 'primary'])->whereNumber('address')->name('store.account.address.primary');
    Route::post('akun/alamat/{address}/hapus', [AccountController::class, 'deleteAddress'])->whereNumber('address')->name('store.account.address.delete');
    Route::post('akun/hapus', [AccountController::class, 'destroy'])->name('store.account.destroy');
});

// Prompt AY: "Quicker Partner", the affiliate programme. 404 while the agency's programme is off. The public pages are
// cached like the others; joining and the dashboard need the customer account of Prompt AX and are never cached.
Route::middleware(['store', 'throttle:store-pages'])->group(function () {
    Route::get('afiliasi', [AffiliateController::class, 'landing'])->name('store.affiliate');
    Route::get('afiliasi/syarat', [AffiliateController::class, 'terms'])->name('store.affiliate.terms');
    Route::get('afiliasi/gabung', [AffiliateController::class, 'joinForm'])->name('store.affiliate.join');
    Route::get('afiliasi/dasbor', [AffiliateController::class, 'dashboard'])->name('store.affiliate.dashboard');
    Route::get('a/{code}', [AffiliateController::class, 'short'])->where('code', '[A-Za-z0-9]{4,16}')->name('store.affiliate.short');
});

Route::middleware(['store', 'throttle:store-login'])->group(function () {
    Route::post('afiliasi/gabung', [AffiliateController::class, 'join'])->name('store.affiliate.join.send');
    Route::post('afiliasi/berhenti', [AffiliateController::class, 'stop'])->name('store.affiliate.stop');
});
