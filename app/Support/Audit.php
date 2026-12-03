<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Tenant;

/** Writes the audit log of personal data use (App\Models\AuditLog): exports, corrections, platform downloads. */
final class Audit
{
    public static function log(string $action, string $description, array $meta = [], ?Tenant $tenant = null): AuditLog
    {
        $tenant ??= app(CurrentTenant::class)->get();

        return AuditLog::query()->create([
            'tenant_id' => $tenant?->getKey(), 'user_id' => auth()->id(), 'action' => $action,
            'description' => mb_substr($description, 0, 500), 'meta' => $meta, 'ip' => request()?->ip(),
        ]);
    }
}
