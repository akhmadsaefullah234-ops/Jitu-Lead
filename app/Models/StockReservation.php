<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The stock one order holds (App\Store\Stock). Lines: [{property_id, variant_id, quantity}] of counted stock only.
 *
 * held: taken from the count; released: given back (cancelled before it shipped, or replaced by a changed order);
 * shipped: the order left (kept taken); awaiting_return: cancelled after it shipped, given back only when CS marks
 * the parcel received back; returned: given back after that.
 */
class StockReservation extends Model
{
    use BelongsToTenant;

    public const HELD = 'held';

    public const RELEASED = 'released';

    public const SHIPPED = 'shipped';

    public const AWAITING_RETURN = 'awaiting_return';

    public const RETURNED = 'returned';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['lines' => 'array', 'settled_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function storeOrder(): BelongsTo
    {
        return $this->belongsTo(StoreOrder::class);
    }
}
