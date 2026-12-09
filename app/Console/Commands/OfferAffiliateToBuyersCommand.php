<?php

namespace App\Console\Commands;

use App\Models\AffiliateProgram;
use App\Models\Tenant;
use App\Store\Affiliates\BuyerOffers;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('affiliates:offer-buyers')]
#[Description('Tawaran afiliasi (Prompt BA): satu pesan per pembeli yang paketnya diterima, sekali per nomor, hanya bila saklar agensi nyala')]
class OfferAffiliateToBuyersCommand extends Command
{
    public function handle(BuyerOffers $offers): int
    {
        $tenants = AffiliateProgram::query()->withoutGlobalScopes()->where('enabled', true)->whereNotNull('configured_at')
            ->where('offer->enabled', true)->pluck('tenant_id');

        foreach (Tenant::query()->whereIn('id', $tenants)->get() as $tenant) {
            try {
                $r = $offers->run($tenant);
            } catch (\Throwable $e) {
                report($e);
                $this->error("{$tenant->slug}: {$e->getMessage()}");

                continue;
            }

            if ($r['sent'] + $r['failed'] > 0) {
                $this->line("{$tenant->slug}: terkirim {$r['sent']}, gagal {$r['failed']}");
            }
        }

        return self::SUCCESS;
    }
}
