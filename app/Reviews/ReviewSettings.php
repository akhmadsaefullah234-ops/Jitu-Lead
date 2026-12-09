<?php

namespace App\Reviews;

use App\Models\Tenant;
use App\Store\PageCache;
use App\Support\CurrentTenant;

/**
 * The two switches of Review Pelanggan (Prompt AG), per agency, both OFF unless the agency's admin turns them on
 * (tenants.ai_settings 'reviews' and 'reviews_ai'; no template, seeder or migration sets them):
 * - reviews: the menu, collecting candidates from chats, and sending approved reviews from the Inbox;
 * - reviews_ai: the AI may send approved reviews to a doubting buyer (needs 'reviews' too).
 * Shops only (retail): a review is about a product the buyer received.
 */
final class ReviewSettings
{
    public static function enabled(?Tenant $tenant = null): bool
    {
        $tenant ??= app(CurrentTenant::class)->get();

        return $tenant !== null && self::forShop($tenant) && (((array) $tenant->ai_settings)['reviews'] ?? false) === true;
    }

    public static function aiSends(?Tenant $tenant = null): bool
    {
        $tenant ??= app(CurrentTenant::class)->get();

        return self::enabled($tenant) && (((array) $tenant->ai_settings)['reviews_ai'] ?? false) === true;
    }

    public static function forShop(?Tenant $tenant = null): bool
    {
        $tenant ??= app(CurrentTenant::class)->get();

        return $tenant !== null && $tenant->industry()->key === 'retail';
    }

    public static function set(Tenant $tenant, string $key, bool $on): void
    {
        $values = array_merge((array) $tenant->ai_settings, [$key => $on]);

        // The AI switch never stays on without the feature.
        if ($key === 'reviews' && ! $on) {
            $values['reviews_ai'] = false;
        }

        $tenant->forceFill(['ai_settings' => $values])->save();
        PageCache::bump($tenant->getKey());
    }
}
