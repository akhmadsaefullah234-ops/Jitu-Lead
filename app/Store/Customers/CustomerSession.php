<?php

namespace App\Store\Customers;

use App\Models\StoreCustomer;
use App\Models\StoreCustomerSession;
use App\Store\StoreHosts;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The signed-in browser of a store customer (Prompt AX). Not Laravel's session: the store routes have none, so the
 * public pages stay without cookies and can be cached. Only the account pages, the checkout and the order page read
 * this cookie, and only the sign-in and sign-out answers set it.
 *
 * The cookie is a random 48-character token; the database keeps its SHA-256 with the host and tenant it was made for.
 * HttpOnly, Secure, SameSite=Lax, no Domain (so each store host has its own) and, by default, the __Host- prefix. It
 * is a store-only token: nothing in the CRM reads it, and the CRM's own session cookie is never set on a store host.
 */
final class CustomerSession
{
    /** The customer this browser is signed in as on this store host, or null. Runs inside the store's tenant. */
    public static function customer(Request $request): ?StoreCustomer
    {
        if ($request->attributes->has('store_customer')) {
            return $request->attributes->get('store_customer');
        }

        $session = self::session($request);
        $customer = $session?->customer;
        $request->attributes->set('store_customer', $customer);

        if ($session !== null && ($session->last_used_at === null || $session->last_used_at->lt(now()->subMinutes(10)))) {
            $session->forceFill(['last_used_at' => now()])->save();
        }

        return $customer;
    }

    /** Signs this browser in: the cookie to send with the answer. */
    public static function start(Request $request, StoreCustomer $customer): Cookie
    {
        // A browser that was signed in already (another number) gets a fresh session.
        self::session($request)?->delete();
        $token = Str::random(48);
        $days = max(1, (int) config('store.customers.session_days', 30));
        $customer->sessions()->create(['token_hash' => hash('sha256', $token), 'host' => self::host($request), 'expires_at' => now()->addDays($days), 'last_used_at' => now()]);
        StoreCustomerSession::query()->where('store_customer_id', $customer->getKey())->where('expires_at', '<', now())->delete();
        $request->attributes->set('store_customer', $customer);

        return self::cookie($token, $days * 24 * 60);
    }

    /** Signs this browser out: the cookie that clears it. */
    public static function end(Request $request): Cookie
    {
        self::session($request)?->delete();
        $request->attributes->set('store_customer', null);

        return self::cookie('', -60 * 24 * 365);
    }

    public static function name(): string
    {
        return (string) config('store.customers.cookie', '__Host-toko_akun');
    }

    private static function session(Request $request): ?StoreCustomerSession
    {
        $token = $request->cookies->get(self::name());

        if (! is_string($token) || preg_match('/^[A-Za-z0-9]{48}$/', $token) !== 1) {
            return null;
        }

        return StoreCustomerSession::query()->with('customer')->where('token_hash', hash('sha256', $token))
            ->where('host', self::host($request))->where('expires_at', '>', now())->first();
    }

    private static function host(Request $request): string
    {
        return StoreHosts::normalize($request->getHost());
    }

    private static function cookie(string $value, int $minutes): Cookie
    {
        return Cookie::create(self::name(), $value, $minutes > 0 ? now()->addMinutes($minutes) : now()->subYear(), '/', null, true, true, false, Cookie::SAMESITE_LAX);
    }
}
