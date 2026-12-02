<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The address an agency's buyer emails come from (Prompt AJ), set only by the platform owner on
 * /admin > Agensi > Email pengirim. Not tenant-scoped: it is always read by tenant_id (App\Mail\AgencySenders),
 * because emails also go out from jobs and webhooks where no tenant is current.
 */
class AgencySender extends Model
{
    protected $attributes = ['verified' => false];

    protected function casts(): array
    {
        return ['verified' => 'boolean'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
