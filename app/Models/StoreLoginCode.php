<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * One request for a store sign-in code (Prompt AX). The code itself is never kept: only its HMAC (code_hash). The
 * number is encrypted; phone_hash and ip_hash count the sending limits. `token` names the request in the code page's
 * address, so the number is not in it. See App\Store\Customers\CustomerLogin.
 */
class StoreLoginCode extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'tenant_id'];

    protected $hidden = ['phone', 'code_hash'];

    protected function casts(): array
    {
        return ['phone' => 'encrypted', 'sent' => 'boolean', 'expires_at' => 'datetime', 'used_at' => 'datetime', 'attempts' => 'integer'];
    }
}
