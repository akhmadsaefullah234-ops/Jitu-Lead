<?php

namespace App\Console\Commands;

use App\Models\AffiliateProgram;
use App\Models\Tenant;
use App\Store\Affiliates\Commissions;
use App\Support\CurrentTenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('affiliates:settle')]
#[Description('Afiliasi toko (Prompt AY): komisi menunggu jadi sah setelah paket diterima + masa tahan, gugur bila batal/gagal antar/retur; tambahan tingkat dan bonus')]
class SettleAffiliatesCommand extends Command
{
    public function handle(Commissions $commissions, CurrentTenant $current): int
    {
        $tenants = AffiliateProgram::query()->withoutGlobalScopes()->whereNotNull('configured_at')->pluck('tenant_id');

        foreach (Tenant::query()->whereIn('id', $tenants)->get() as $tenant) {
            try {
                $r = $current->run($tenant, fn () => $commissions->settle());
            } catch (\Throwable $e) {
                report($e);
                $this->error("{$tenant->slug}: {$e->getMessage()}");

                continue;
            }

            if (array_sum($r) > 0) {
                $this->line("{$tenant->slug}: sah {$r['approved']}, gugur {$r['void']}, bonus/tambahan {$r['bonuses']}");
            }
        }

        return self::SUCCESS;
    }
}
