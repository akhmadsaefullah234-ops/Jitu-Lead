<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Store\PageCache;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One colour or size of a product. Its own price and compare price are optional (null = the product's). Its stock
 * is optional too: null means unlimited, a number is counted down by App\Store\Stock when an order is made.
 */
#[Fillable(['property_id', 'name', 'sku', 'price', 'compare_price', 'stock', 'position', 'active'])]
class ProductVariant extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['price' => 'integer', 'compare_price' => 'integer', 'stock' => 'integer', 'position' => 'integer', 'active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saved(fn (self $v) => PageCache::bump($v->tenant_id));
        // A count typed by the agency (Produk > Toko online): kept in the stock history. Orders change it in Stock.
        static::saved(function (self $v) {
            if ($v->wasChanged('stock') || ($v->wasRecentlyCreated && $v->stock !== null)) {
                StockMovement::adjusted($v->property_id, $v->getKey(), $v->wasRecentlyCreated ? null : $v->getOriginal('stock'), $v->stock);
            }
        });
        static::deleted(fn (self $v) => PageCache::bump($v->tenant_id));
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    /** The price paid: the variant's own, else the product's. */
    public function effectivePrice(?Property $product = null): ?int
    {
        $product ??= $this->product;

        return $this->price ?? ($product?->price_from !== null ? (int) $product->price_from : null);
    }

    public function tracksStock(): bool
    {
        return $this->stock !== null;
    }

    public function inStock(int $quantity = 1): bool
    {
        return $this->active && ($this->stock === null || $this->stock >= $quantity);
    }
}
