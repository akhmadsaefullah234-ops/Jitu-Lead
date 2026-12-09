<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One checkout of the online store, with what the server worked out (never what the browser sent): the lines with
 * their prices, the shipping cost after promos, the total, and the way of paying. The CRM side of the order lives on
 * its lead (App\Actions\RecordOrder), like an order from the chat.
 *
 * Statuses: recorded (in the CRM flow), cod_check (COD waiting for the buyer's OK on WhatsApp), review (the lead
 * already had an open order: CS decides, nothing was overwritten), cancelled.
 */
class StoreOrder extends Model
{
    use BelongsToTenant;

    public const RECORDED = 'recorded';

    public const COD_CHECK = 'cod_check';

    public const REVIEW = 'review';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [
        self::RECORDED => 'Masuk CRM', self::COD_CHECK => 'Menunggu OK COD', self::REVIEW => 'Perlu dicek CS', self::CANCELLED => 'Dibatalkan',
    ];

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['items' => 'array', 'campaign' => 'array', 'crm_order' => 'array'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** Prompt AY: the affiliate whose link brought this order, if any. */
    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class);
    }

    public function commission(): HasOne
    {
        return $this->hasOne(AffiliateCommission::class);
    }

    public function reservation(): HasOne
    {
        return $this->hasOne(StockReservation::class);
    }
}
