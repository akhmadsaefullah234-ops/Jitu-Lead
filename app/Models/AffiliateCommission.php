<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an affiliate's earnings (Prompt AY).
 *
 * - order: one per store order that carried the affiliate's link. Its amount and the tier extras (rules) are frozen
 *   when the order is made, so a later change of the settings never changes it. pending -> approved (the parcel was
 *   DELIVERED and the holding days for returns passed) -> paid; void when the order is cancelled, the delivery fails
 *   or the parcel comes back.
 * - tier: the extra per package of the month's tier (month = the month the parcels were delivered), added as the
 *   month's count grows; never taken back.
 * - first_sale, monthly: bonuses, each its own line.
 */
class AffiliateCommission extends Model
{
    use BelongsToTenant;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const PAID = 'paid';

    public const VOID = 'void';

    public const STATUSES = [self::PENDING => 'Menunggu', self::APPROVED => 'Sah', self::PAID => 'Dibayar', self::VOID => 'Gugur'];

    public const ORDER = 'order';

    public const TIER = 'tier';

    public const FIRST_SALE = 'first_sale';

    public const MONTHLY = 'monthly';

    public const TYPES = [self::ORDER => 'Pesanan', self::TIER => 'Tambahan tingkat', self::FIRST_SALE => 'Bonus penjualan pertama', self::MONTHLY => 'Bonus bulanan'];

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['rules' => 'array', 'amount' => 'integer', 'packages' => 'integer', 'delivered_at' => 'datetime', 'approved_at' => 'datetime'];
    }

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(StoreOrder::class, 'store_order_id');
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(AffiliatePayout::class, 'affiliate_payout_id');
    }
}
