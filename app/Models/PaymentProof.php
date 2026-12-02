<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One transfer proof a buyer uploaded on /bukti/{token}: a private file on the "proofs" disk, opened only by members of
 * the agency who may see the lead (App\Http\Controllers\PaymentProofFileController).
 */
class PaymentProof extends Model
{
    use BelongsToTenant;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['rejected_at' => 'datetime', 'size' => 'integer'];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(PaymentProofLink::class, 'payment_proof_link_id');
    }

    public function isPdf(): bool
    {
        return $this->mime === 'application/pdf';
    }
}
