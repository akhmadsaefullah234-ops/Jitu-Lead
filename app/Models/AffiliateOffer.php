<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The affiliate programme offered to one buyer's WhatsApp number (Prompt BA): one row per number and agency, for
 * life. The number is kept only as a hash (App\Store\OrderGuard::hash) and the message text is never kept here.
 * See App\Store\Affiliates\BuyerOffers.
 */
class AffiliateOffer extends Model
{
    use BelongsToTenant;

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const OPTED_OUT = 'opted_out';

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['offered_at' => 'datetime', 'opted_out_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
