<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Store\OrderGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A buyer who chose to keep an account at an agency's online store (Prompt AX). Signing up is never required: the
 * checkout works without it. The WhatsApp number is proven by a one-time code (App\Store\Customers\CustomerLogin)
 * before anything is shown. One per (agency, number); linked to the buyer's lead (one buyer = one lead) once there
 * is one. Deleting the account removes this row, its addresses and its sessions; store orders and the CRM stay.
 *
 * phone_hash is App\Store\OrderGuard::hash of the number, the same hash store_orders keep, so "Pesanan saya" and the
 * CRM's order counts find the orders typed with this number without keeping the number on the orders.
 */
class StoreCustomer extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['promo_opt_in' => false];

    protected function casts(): array
    {
        return ['promo_opt_in' => 'boolean', 'promo_opt_in_at' => 'datetime', 'verified_at' => 'datetime', 'last_login_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(function (StoreCustomer $customer) {
            if ($customer->isDirty('phone')) {
                $customer->phone_hash = OrderGuard::hash((string) $customer->phone);
            }
        });
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(StoreCustomerAddress::class)->orderByDesc('is_primary')->orderBy('id');
    }

    public function primaryAddress(): HasOne
    {
        return $this->hasOne(StoreCustomerAddress::class)->orderByDesc('is_primary')->orderBy('id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(StoreCustomerSession::class);
    }

    /** @return Builder<StoreOrder> the store orders typed with this number (cancelled ones too) */
    public function orders(): Builder
    {
        return StoreOrder::query()->where('phone_hash', $this->phone_hash);
    }

    /** 0812xxxxxxxx, as people write it. */
    public function localPhone(): string
    {
        $digits = ltrim((string) $this->phone, '+');

        return str_starts_with($digits, '62') ? '0'.substr($digits, 2) : $digits;
    }

    /** Agrees or withdraws the promo consent; the time is kept only while it is given. */
    public function setPromo(bool $yes): void
    {
        if ($yes && ! $this->promo_opt_in) {
            $this->forceFill(['promo_opt_in' => true, 'promo_opt_in_at' => now()]);
        } elseif (! $yes) {
            $this->forceFill(['promo_opt_in' => false, 'promo_opt_in_at' => null]);
        }
    }
}
