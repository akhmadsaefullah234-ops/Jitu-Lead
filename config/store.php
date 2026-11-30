<?php

/*
 * Toko online (Prompt AA, tahap 1). The switch per agency is stores.enabled, turned on only by the platform owner
 * (/admin > Agensi > Toko online); every agency starts with it off. See docs/store.md and docs/store-domain.md.
 */
return [

    // Default subdomain of every store: {subdomain}.{base_domain}, e.g. quicker.toko.jitulead.id. Empty: only custom domains.
    'base_domain' => env('STORE_BASE_DOMAIN'),

    // Hosts that serve the CRM, the admin, logins and webhooks (besides the host of APP_URL), comma separated.
    // A request for a host that is neither one of these nor a store is refused (404).
    'app_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('STORE_APP_HOSTS', ''))))),

    // Refuse unknown hosts. Off only while moving servers; localhost and 127.0.0.1 always reach the app (health checks).
    'reject_unknown_hosts' => (bool) env('STORE_REJECT_UNKNOWN_HOSTS', true),

    // Seconds a public store page is kept in the cache, and what a CDN in front may keep it (s-maxage).
    'page_cache_seconds' => (int) env('STORE_PAGE_CACHE_SECONDS', 600),
    'cdn_max_age' => (int) env('STORE_CDN_MAX_AGE', 120),

    // Optional CDN address in front of /storage (product photos, logos), e.g. https://cdn.quicker.id. Empty: same host.
    'asset_url' => env('STORE_ASSET_URL'),

    // Abuse limits of the checkout (App\Store\OrderGuard). Counted per store.
    'limits' => [
        'orders_per_phone_per_day' => (int) env('STORE_ORDERS_PER_PHONE_PER_DAY', 3),
        'orders_per_ip_per_day' => (int) env('STORE_ORDERS_PER_IP_PER_DAY', 6),
        'open_cod_per_phone' => (int) env('STORE_OPEN_COD_PER_PHONE', 1),
        'checkout_per_minute' => (int) env('STORE_CHECKOUT_PER_MINUTE', 5),
        'pages_per_minute' => (int) env('STORE_PAGES_PER_MINUTE', 240),
        'cart_per_minute' => (int) env('STORE_CART_PER_MINUTE', 60),
    ],

    // Product photos: the longest side of the large and the small (list, thumbnail) picture.
    'image_edge' => 1200,
    'thumb_edge' => 480,
];
