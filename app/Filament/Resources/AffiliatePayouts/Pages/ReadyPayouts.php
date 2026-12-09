<?php

namespace App\Filament\Resources\AffiliatePayouts\Pages;

use App\Filament\Concerns\InSettingsAndTools;
use App\Filament\Resources\AffiliatePayouts\AffiliatePayoutResource;
use App\Filament\Resources\Affiliates\AffiliateResource;
use App\Models\AffiliateProgram;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ReadyPayouts extends ListRecords
{
    use InSettingsAndTools;

    protected static string $resource = AffiliatePayoutResource::class;

    protected static ?string $title = 'Siap bayar';

    public function getSubheading(): ?string
    {
        $settings = AffiliateProgram::current()->settings();

        return 'Komisi sah minimal Rp'.number_format($settings->minPayout(), 0, ',', '.').', dibayar tiap '.$settings->payoutDay()
            .'. Transfer manual dari rekening Anda, lalu tekan Tandai dibayar. Di bawah minimal, komisi terbawa ke minggu berikutnya.';
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('back')->label('Daftar afiliasi')->color('gray')->url(fn () => AffiliateResource::getUrl())];
    }

    /** @return array<string> */
    public function getBreadcrumbs(): array
    {
        return [AffiliateResource::getUrl() => 'Afiliasi', 'Siap bayar'];
    }
}
