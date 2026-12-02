<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A buyer's signed upload page for the transfer proof (/bukti/{token}, App\Digital\PaymentProofs). The token is never
 * written to the lead's activity or given to the AI.
 */
class PaymentProofLink extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function proofs(): HasMany
    {
        return $this->hasMany(PaymentProof::class);
    }

    public function expired(): bool
    {
        return $this->expires_at->isPast();
    }
}
