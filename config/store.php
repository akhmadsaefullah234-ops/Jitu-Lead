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

    // Customer accounts (Prompt AX): optional sign-in with a WhatsApp number and a one-time code sent from the agency's
    // connected WhatsApp gateway number. Never needed to order. See docs/store.md.
    'customers' => [
        'code_minutes' => 5,
        'code_attempts' => 5,
        // Codes sent per number, per visitor (IP) and per store in 24 hours, and the wait before another to one number.
        'codes_per_phone_per_day' => (int) env('STORE_CODES_PER_PHONE_PER_DAY', 5),
        'codes_per_ip_per_day' => (int) env('STORE_CODES_PER_IP_PER_DAY', 10),
        'codes_per_store_per_day' => (int) env('STORE_CODES_PER_STORE_PER_DAY', 300),
        'resend_seconds' => 60,
        // Sign-in requests and code checks per visitor per minute (route rate limit).
        'login_per_minute' => (int) env('STORE_LOGIN_PER_MINUTE', 10),
        // How long a signed-in browser stays signed in.
        'session_days' => (int) env('STORE_SESSION_DAYS', 30),
        // The cookie. The __Host- prefix makes browsers keep it for this exact host only, over HTTPS, path /.
        'cookie' => env('STORE_CUSTOMER_COOKIE', '__Host-toko_akun'),
    ],

    // Affiliate programme (Prompt AY). Off per agency until its owner saves the amounts and switches it on (Pengaturan &
    // Alat > Afiliasi); every amount lives there, not here. See docs/store.md "Afiliasi".
    'affiliates' => [
        // The last affiliate link clicked counts for this many days.
        'attribution_days' => 30,
        // The attribution cookie, set only when an affiliate link is opened. __Host-: this exact host, HTTPS, path /.
        'cookie' => env('STORE_AFFILIATE_COOKIE', '__Host-toko_ref'),
        // Commission + highest tier extra of one package may not pass this (the ad cost of one closing).
        'max_per_package' => (int) env('STORE_AFFILIATE_MAX_PER_PACKAGE', 80000),
        // Sign-ups per visitor (IP) per day, besides the route rate limit.
        'joins_per_ip_per_day' => (int) env('STORE_AFFILIATE_JOINS_PER_IP_PER_DAY', 5),
        // Rows on the monthly leaderboard (nickname and package count only).
        'leaderboard' => 10,
    ],

    // Product photos: the longest side of the large and the small (list, thumbnail) picture.
    'image_edge' => 1200,
    'thumb_edge' => 480,
];
