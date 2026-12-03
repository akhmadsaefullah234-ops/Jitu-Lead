<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of an agency's consent (App\Privacy\PlatformLeadConsent): granted or revoked, by whom, with which text.
 * Never updated or deleted by the app; the newest row of a kind is the agency's current choice.
 */
#[Fillable(['tenant_id', 'kind', 'granted', 'text_version', 'text', 'user_id', 'ip'])]
class DataConsent extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['granted' => 'boolean', 'created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
