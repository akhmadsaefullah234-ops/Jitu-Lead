<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Store\PageCache;
use App\Store\ProductImages;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** A product photo on the store: the large picture (path) and the small one for lists (thumb_path), both public. */
#[Fillable(['property_id', 'path', 'thumb_path', 'alt', 'position'])]
class ProductImage extends Model
{
    use BelongsToTenant;

    protected static function booted(): void
    {
        // The small picture is made whenever a new large one is stored (the upload already made the large one smaller).
        static::saving(function (self $image) {
            if ($image->isDirty('path') && filled($image->path)) {
                $image->thumb_path = ProductImages::thumbnail((string) $image->path);
            }
        });
        static::saved(fn (self $i) => PageCache::bump($i->tenant_id));
        static::deleted(function (self $image) {
            Storage::disk('public')->delete(array_filter([$image->path, $image->thumb_path]));
            PageCache::bump($image->tenant_id);
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    public function url(): string
    {
        return ProductImages::url((string) $this->path);
    }

    public function thumbUrl(): string
    {
        return ProductImages::url((string) ($this->thumb_path ?: $this->path));
    }
}
