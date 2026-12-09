<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A saved address of a store customer (Prompt AX). `parts` are the address parts exactly as the checkout's address
 * field sends them (App\Store\CheckoutForm), so a saved address passes App\Leads\AddressCheck the same way a typed one
 * does; `summary` is the one-line text shown in the account.
 */
class StoreCustomerAddress extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['parts' => 'array', 'is_primary' => 'boolean'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(StoreCustomer::class, 'store_customer_id');
    }
}
