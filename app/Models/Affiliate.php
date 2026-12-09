<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A member of the store's affiliate programme (Prompt AY): a store customer (Prompt AX account, number proven by a
 * WhatsApp code) who joined. One per (agency, number). The payout account (bank or e-wallet, number, holder) is
 * encrypted and shown only to the agency's admins on the payout list; never on the affiliate's dashboard after it is
 * saved, never in exports other than the admin's payout list.
 *
 * Statuses: pending (waiting for the owner when "setujui manual" is on), active, suspended (by the owner), stopped
 * (the affiliate left). Only an active affiliate's link earns.
 */
class Affiliate extends Model
{
    use BelongsToTenant;

    public const PENDING = 'pending';

    public const ACTIVE = 'active';

    public const SUSPENDED = 'suspended';

    public const STOPPED = 'stopped';

    public const STATUSES = [self::PENDING => 'Menunggu', self::ACTIVE => 'Aktif', self::SUSPENDED => 'Ditangguhkan', self::STOPPED => 'Berhenti'];

    public const CHANNELS = ['instagram' => 'Instagram', 'tiktok' => 'TikTok', 'whatsapp' => 'WhatsApp', 'lainnya' => 'Lainnya'];

    protected $guarded = ['id', 'tenant_id'];

    protected $hidden = ['payout_provider', 'payout_number', 'payout_holder', 'phone_hash', 'device_hashes'];

    protected function casts(): array
    {
        return [
            'payout_provider' => 'encrypted', 'payout_number' => 'encrypted', 'payout_holder' => 'encrypted', 'device_hashes' => 'array',
            'terms_accepted_at' => 'datetime', 'approved_at' => 'datetime', 'suspended_at' => 'datetime', 'stopped_at' => 'datetime', 'sample_sent_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(StoreCustomer::class, 'store_customer_id');
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(AffiliateCommission::class);
    }

    public function clicks(): HasMany
    {
        return $this->hasMany(AffiliateClick::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(AffiliatePayout::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    /** "BCA 1234567890 a.n. Sari": what the owner needs to pay, for the admin's payout list only. */
    public function payoutLine(): string
    {
        return trim($this->payout_provider.' '.$this->payout_number.' a.n. '.$this->payout_holder);
    }

    /** The account as the affiliate sees it once saved: the provider and the last 4 digits only. */
    public function maskedPayout(): string
    {
        $digits = preg_replace('/\D/', '', (string) $this->payout_number);

        return trim($this->payout_provider.' ••••'.substr((string) $digits, -4));
    }
}
