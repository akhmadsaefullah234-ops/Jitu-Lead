<?php

namespace App\Store;

use App\Models\Store;

/**
 * Which part of the platform a host belongs to (Prompt AA):
 * - the app: the host of APP_URL, STORE_APP_HOSTS, localhost and 127.0.0.1. CRM, admin, login, webhooks, landing
 *   pages and forms answer here, exactly as before; store routes never do.
 * - a store: {subdomain}.STORE_BASE_DOMAIN, or the agency's own domain (with or without www.), only while the
 *   platform owner has the store switched on and the agency is not suspended. Only store routes answer here.
 * - anything else: refused (404).
 */
final class StoreHosts
{
    /** The internal path prefix store routes live under; reachable only through a store host. */
    public const PREFIX = '_toko';

    public static function normalize(string $host): string
    {
        return rtrim(mb_strtolower(trim($host)), '.');
    }

    public static function isAppHost(string $host): bool
    {
        $host = self::normalize($host);
        $app = self::normalize((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $host === $app || in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            || in_array($host, array_map(self::normalize(...), (array) config('store.app_hosts')), true);
    }

    /** The switched-on store this host belongs to, or null. */
    public static function find(string $host): ?Store
    {
        $host = self::normalize($host);

        if ($host === '' || strlen($host) > 253 || ! preg_match('/^[a-z0-9.-]+$/', $host)) {
            return null;
        }

        $base = self::normalize((string) config('store.base_domain'));
        $query = Store::query()->withoutGlobalScopes()->where('enabled', true)
            ->whereHas('tenant', fn ($q) => $q->where('status', '!=', 'suspended'));

        if ($base !== '' && str_ends_with($host, '.'.$base)) {
            $sub = substr($host, 0, -strlen('.'.$base));

            return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $sub) ? $query->where('subdomain', $sub)->first() : null;
        }

        $bare = str_starts_with($host, 'www.') ? substr($host, 4) : $host;

        return $query->whereIn('domain', array_unique([$host, $bare, 'www.'.$bare]))->first();
    }

    /** A subdomain the platform owner may give a store: letters, digits and dashes, not a name the platform needs. */
    public static function validSubdomain(string $sub): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $sub) === 1
            && ! in_array($sub, ['www', 'app', 'admin', 'api', 'mail', 'smtp', 'webmail', 'cdn', 'static', 'staging', 'dev', 'ns1', 'ns2'], true);
    }

    /** A domain an agency may point at its store: a plain host name, never the app's own hosts. */
    public static function validDomain(string $domain): bool
    {
        $domain = self::normalize($domain);
        $base = self::normalize((string) config('store.base_domain'));

        return preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain) === 1
            && ! self::isAppHost($domain) && ($base === '' || ($domain !== $base && ! str_ends_with($domain, '.'.$base)));
    }
}
