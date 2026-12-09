<?php

namespace App\Filament\Resources\Affiliates\Pages;

use App\Filament\Concerns\InSettingsAndTools;
use App\Filament\Pages\AffiliateSettingsPage;
use App\Filament\Resources\AffiliatePayouts\AffiliatePayoutResource;
use App\Filament\Resources\Affiliates\AffiliateResource;
use App\Store\Affiliates\ExportAffiliatesCsv;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListAffiliates extends ListRecords
{
    use InSettingsAndTools;

    protected static string $resource = AffiliateResource::class;

    public function getSubheading(): ?string
    {
        return 'Anggota program afiliasi toko. Komisi menunggu jadi sah setelah paket diterima dan lewat masa tahan; dibayar manual dari Siap bayar.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('payouts')->label('Siap bayar')->icon(Heroicon::OutlinedBanknotes)->url(fn () => AffiliatePayoutResource::getUrl()),
            Action::make('settings')->label('Pengaturan program')->color('gray')->icon(Heroicon::OutlinedCog6Tooth)->url(fn () => AffiliateSettingsPage::getUrl()),
            Action::make('export')->label('Ekspor CSV')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')->action(fn () => $this->exportCsv()),
        ];
    }

    public function exportCsv()
    {
        abort_unless(AffiliateResource::canAccess(), 403);
        $query = $this->getFilteredTableQuery();

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            app(ExportAffiliatesCsv::class)($query, $out);
            fclose($out);
        }, 'afiliasi-'.now()->format('Y-m-d-Hi').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
