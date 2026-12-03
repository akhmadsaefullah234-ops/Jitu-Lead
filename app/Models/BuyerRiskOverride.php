<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An admin's correction of one buyer's delivery-risk level (App\Shipping\Buyers\BuyerRisk). level null = removed. */
#[Fillable(['phone', 'level', 'note', 'user_id'])]
class BuyerRiskOverride extends Model
{
    use BelongsToTenant;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
