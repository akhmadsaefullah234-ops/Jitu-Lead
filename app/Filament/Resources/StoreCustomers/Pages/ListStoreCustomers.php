<?php

namespace App\Filament\Resources\StoreCustomers\Pages;

use App\Filament\Concerns\InSettingsAndTools;
use App\Filament\Resources\StoreCustomers\StoreCustomerResource;
use App\Store\Customers\ExportCustomersCsv;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListStoreCustomers extends ListRecords
{
    use InSettingsAndTools;

    protected static string $resource = StoreCustomerResource::class;

    public function getSubheading(): ?string
    {
        return 'Pembeli yang memilih menyimpan akun di toko online. Daftar tidak wajib: pembeli tanpa akun tetap tercatat sebagai lead.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')->label('Ekspor CSV')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                ->tooltip('Unduh pelanggan sesuai pencarian dan filter yang sedang aktif')
                ->visible(fn () => StoreCustomerResource::canExport())
                ->action(fn () => $this->exportCsv()),
        ];
    }

    public function exportCsv()
    {
        abort_unless(StoreCustomerResource::canExport(), 403);
        $query = $this->getFilteredTableQuery();

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            app(ExportCustomersCsv::class)($query, $out);
            fclose($out);
        }, 'pelanggan-toko-'.now()->format('Y-m-d-Hi').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
