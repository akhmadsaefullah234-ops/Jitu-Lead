<?php

namespace App\Store\Affiliates;

use App\Models\Affiliate;
use App\Models\AffiliateClick;
use App\Models\AffiliateProgram;
use App\Models\Property;
use App\Store\OrderGuard;
use App\Store\PageCache;
use App\Store\StoreHosts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Affiliate links of the store (Prompt AY): any store page with ?ref=KODE, and the short link /a/KODE.
 *
 * Only such a link sets the attribution cookie: the visit is counted (affiliate_clicks), the browser gets a random
 * token in the cookie, and is sent on to the same page without ?ref=. Every other public page stays without
 * Set-Cookie and keeps being cached, and the cached page itself never depends on the link. A link of an unknown,
 * suspended or stopped affiliate, or of a store whose programme is off, sets nothing.
 *
 * The last link clicked wins for 30 days (ProgramSettings::attributionDays): each click replaces the cookie.
 */
final class AffiliateLinks
{
    public static function cookieName(): string
    {
        return (string) config('store.affiliates.cookie', '__Host-toko_ref');
    }

    /** A code as typed in a link: letters and digits, any case. */
    public static function cleanCode(mixed $code): ?string
    {
        $code = is_scalar($code) ? Str::upper(trim((string) $code)) : '';

        return preg_match('/^[A-Z0-9]{4,16}$/', $code) === 1 ? $code : null;
    }

    /**
     * The opened link: counted, the cookie set, and the browser sent to $path without ?ref=. Null when the link
     * does not count (programme off, unknown or inactive affiliate): the caller serves the page as usual.
     */
    public static function visit(Request $request, mixed $code, string $path, ?int $propertyId = null): ?RedirectResponse
    {
        $code = self::cleanCode($code);

        if ($code === null || AffiliateProgram::live() === null) {
            return null;
        }

        $affiliate = Affiliate::query()->where('code', $code)->where('status', Affiliate::ACTIVE)->first();

        if ($affiliate === null) {
            return null;
        }

        $token = Str::random(40);
        $affiliate->clicks()->create([
            'token_hash' => hash('sha256', $token), 'property_id' => $propertyId, 'device_hash' => self::device($request), 'created_at' => now(),
        ]);

        $query = $request->query();
        unset($query['ref']);
        $response = redirect($path.($query !== [] ? '?'.http_build_query($query) : ''), 302);
        $response->headers->setCookie(Cookie::create(self::cookieName(), $token, now()->addDays(ProgramSettings::attributionDays()), '/', null, true, true, false, Cookie::SAMESITE_LAX));
        PageCache::privateHeaders($response);

        return $response;
    }

    /** The click this browser's cookie points to, if it is still inside the attribution window and its affiliate earns. */
    public static function click(Request $request): ?AffiliateClick
    {
        $token = $request->cookies->get(self::cookieName());

        if (! is_string($token) || preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
            return null;
        }

        return AffiliateClick::query()->with('affiliate')->where('token_hash', hash('sha256', $token))
            ->where('created_at', '>=', now()->subDays(ProgramSettings::attributionDays()))
            ->whereHas('affiliate', fn ($q) => $q->where('status', Affiliate::ACTIVE))->first();
    }

    /** A keyed hash of this browser (IP + user agent): compares devices without keeping either. */
    public static function device(Request $request): string
    {
        return OrderGuard::hash('device|'.$request->ip().'|'.mb_substr((string) $request->userAgent(), 0, 300));
    }

    /** The store path of this request (the internal /_toko prefix taken off). */
    public static function publicPath(Request $request): string
    {
        $path = '/'.ltrim($request->getPathInfo(), '/');
        $prefix = '/'.StoreHosts::PREFIX;

        if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
            $path = substr($path, strlen($prefix)) ?: '/';
        }

        return $path;
    }

    public static function productId(string $slug): ?int
    {
        return Property::query()->where('store_visible', true)->where('slug', $slug)->value('id');
    }
}
