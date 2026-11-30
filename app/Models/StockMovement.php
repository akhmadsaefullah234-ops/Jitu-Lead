<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One change of a stock count: an order (negative), a release or return (positive), or an edit by the agency. */
class StockMovement extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /** The agency set a count by hand: from (null = unlimited or new) to (null = unlimited now). */
    public static function adjusted(int $propertyId, ?int $variantId, ?int $from, ?int $to): void
    {
        if ($from === $to) {
            return;
        }

        static::query()->create([
            'property_id' => $propertyId, 'product_variant_id' => $variantId, 'change' => ($to ?? 0) - ($from ?? 0), 'stock_after' => $to,
            'reason' => 'adjust', 'user_id' => auth()->id(), 'note' => $to === null ? 'Stok dibuat tanpa batas' : ($from === null ? 'Stok awal' : 'Stok diubah'),
        ]);
    }
}
