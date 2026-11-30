<?php

namespace App\Store;

use App\LandingPages\ImageOptimizer;
use App\Support\CurrentTenant;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Store photos are made smaller when they are uploaded (App\LandingPages\ImageOptimizer, WebP when this PHP can):
 * a large picture for the product page and a small one for lists. Pages load them lazily with both sizes in srcset.
 * Their address goes through STORE_ASSET_URL when a CDN is set.
 */
final class ProductImages
{
    public static function store(TemporaryUploadedFile $file): string
    {
        return ImageOptimizer::store($file, self::directory(), (int) config('store.image_edge', 1200));
    }

    public static function storeLogo(TemporaryUploadedFile $file): string
    {
        return ImageOptimizer::store($file, self::directory().'/brand', 600);
    }

    public static function storeBanner(TemporaryUploadedFile $file): string
    {
        return ImageOptimizer::store($file, self::directory().'/brand', 1600);
    }

    /** The small picture of a stored one, or null when it cannot be made (the large one is used then). */
    public static function thumbnail(string $path): ?string
    {
        $disk = Storage::disk('public');

        if (! $disk->exists($path)) {
            return null;
        }

        $encoded = ImageOptimizer::encode($disk->path($path), (int) config('store.thumb_edge', 480));

        if ($encoded === null) {
            return null;
        }

        $thumb = trim(dirname($path), '/').'/thumbs/'.Str::uuid().'.'.$encoded['ext'];
        $disk->put($thumb, $encoded['bytes'], 'public');

        return $thumb;
    }

    public static function url(string $path): string
    {
        $base = rtrim((string) config('store.asset_url'), '/');

        return $base !== '' ? $base.'/storage/'.ltrim($path, '/') : Storage::disk('public')->url($path);
    }

    private static function directory(): string
    {
        return 'store/'.app(CurrentTenant::class)->id();
    }
}
