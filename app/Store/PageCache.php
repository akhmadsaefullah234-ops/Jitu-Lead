<?php

namespace App\Store;

use App\Models\Store;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public store pages (home, lists, product, static pages) are rendered once and kept in the cache as plain HTML
 * strings (cache.serializable_classes stays false). Any change to the store, a product, a variant, a photo, or a
 * stock count that changes what a page shows bumps stores.cache_version, so every page key changes at once.
 * Cart, checkout and the order page are never cached.
 *
 * The responses also carry Cache-Control for a CDN in front (s-maxage); see docs/store-domain.md.
 */
final class PageCache
{
    /** Raised when the store's templates change (Prompt AW; 3: account link, Prompt AX), so no page rendered by older templates is served. */
    public const TEMPLATE = 3;

    public static function bump(?int $tenantId): void
    {
        if ($tenantId !== null) {
            DB::table('stores')->where('tenant_id', $tenantId)->increment('cache_version');
        }
    }

    /** @param  Closure(): string  $render */
    public static function remember(Store $store, string $key, Closure $render): string
    {
        $ttl = max(0, (int) config('store.page_cache_seconds'));

        if ($ttl === 0) {
            return $render();
        }

        $cacheKey = 'store-page.'.$store->getKey().'.v'.$store->cache_version.'.t'.self::TEMPLATE.'.'.md5($key);
        $html = Cache::get($cacheKey);

        if (is_string($html)) {
            return $html;
        }

        $html = $render();
        Cache::put($cacheKey, $html, $ttl);

        return $html;
    }

    /** Public, cacheable by a CDN for a short while. */
    public static function publicHeaders(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'public, max-age=60, s-maxage='.max(0, (int) config('store.cdn_max_age')));
        $response->headers->set('Vary', 'Accept-Encoding');

        return $response;
    }

    /** Cart, checkout, order: never kept by a browser or a CDN, never indexed. */
    public static function privateHeaders(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
