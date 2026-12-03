<?php

namespace App\Filament\Resources\Shipments\Pages;

use App\Filament\Pages\BuyerHistoryPage;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Models\LabelBatch;
use App\Models\Shipment;
use App\Shipping\Shipments\LabelSheet;
use App\Support\CurrentTenant;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class ListShipments extends ListRecords
{
    protected static string $resource = ShipmentResource::class;

    public function getTabs(): array
    {
        $tabs = [];

        foreach (Shipment::TABS as $key => $label) {
            $count = ShipmentResource::getEloquentQuery()->tab($key)->count();
            // Unprinted: oldest first, the order they are printed in; failed pickups and deliveries: the oldest failure first; the others newest first.
            $tabs[$key] = Tab::make($label)->badge($count ?: null)->badgeColor(match ($key) {
                'action', 'pickup_failed', 'delivery_failed' => 'danger', 'unprinted', 'balance' => 'warning', default => 'gray'
            })
                ->modifyQueryUsing(fn (Builder $query) => match ($key) {
                    'pickup_failed' => $query->tab($key)->oldestPickupFailure(),
                    'delivery_failed' => $query->tab($key)->oldestDeliveryFailure(),
                    default => $query->tab($key)->orderBy('created_at', $key === 'unprinted' ? 'asc' : 'desc'),
                });
        }

        return $tabs;
    }

    /** The provider's balance when it is below the agency's warning level, or parcels are waiting for it. */
    public function getSubheading(): ?HtmlString
    {
        $parts = array_filter([ShipmentResource::trackingWarning(), ShipmentResource::balanceWarning()]);

        return $parts === [] ? null : new HtmlString(implode(' ', array_map('strval', $parts)));
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'unprinted';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('printAll')
                ->label(fn () => 'Cetak semua yang belum dicetak ('.$this->unprinted()->count().')')
                ->icon(Heroicon::OutlinedPrinter)->size('lg')
                ->disabled(fn () => $this->unprinted()->count() === 0)
                ->modalHeading(fn () => $this->onPickupFailed() ? 'Cetak semua label gagal dijemput yang belum dicetak' : 'Cetak semua label yang belum dicetak')
                ->modalDescription(fn () => $this->onPickupFailed()
                    ? 'Satu PDF berisi label paket di tab ini yang belum dicetak, urut dari yang paling lama gagal. Paket tetap di tab "Gagal dijemput" sampai status kurir berubah.'
                    : 'Satu PDF berisi semua label, urut dari resi terlama. Setelah PDF jadi, kiriman pindah ke tab "Sudah dicetak".')
                ->modalSubmitActionLabel('Cetak')
                ->schema([ShipmentResource::packingToggle()])
                ->action(fn (array $data) => ShipmentResource::printNow($this->ordered($this->unprinted())->with('lead')->get(), $this, (bool) ($data['packing_list'] ?? false))),
            ShipmentResource::copyAwbsAction('copyAwbs', fn () => $this->getFilteredSortedTableQuery()->with('lead:id,name')->get())
                ->visible(fn () => $this->onPickupFailed()),
            Action::make('buyers')->label('Riwayat Pembeli')->icon(Heroicon::OutlinedUserGroup)->color('gray')
                ->visible(fn () => BuyerHistoryPage::canAccess())->url(fn () => BuyerHistoryPage::getUrl()),
            Action::make('history')->label('Riwayat cetak')->icon(Heroicon::OutlinedClock)->color('gray')
                ->modalHeading('Riwayat cetak label')->modalSubmitAction(false)->modalCancelActionLabel('Tutup')
                ->schema([Text::make(fn () => $this->history())]),
        ];
    }

    /**
     * What "Cetak semua" prints: the unprinted tab, oldest resi first; on "Gagal dijemput" the parcels of that tab
     * not printed yet, oldest failure first (they stay in that tab after printing).
     */
    private function unprinted(): Builder
    {
        return $this->onPickupFailed()
            ? ShipmentResource::getEloquentQuery()->tab('pickup_failed')->whereNull('printed_at')
                ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', Shipment::MANUAL))->whereNotNull('awb')
            : ShipmentResource::getEloquentQuery()->tab('unprinted');
    }

    private function ordered(Builder $query): Builder
    {
        return $this->onPickupFailed() ? $query->oldestPickupFailure() : $query->orderBy('created_at');
    }

    public function onPickupFailed(): bool
    {
        return $this->activeTab === 'pickup_failed';
    }

    /** The last print runs, each with a fresh link while its PDF is kept. Agents see their own runs. */
    private function history(): HtmlString
    {
        $current = app(CurrentTenant::class);
        $tenant = $current->get();
        $tz = $tenant?->timezone ?: 'Asia/Jakarta';
        $batches = LabelBatch::query()->with('user:id,name')
            ->when(! ($current->roleOf(auth()->user())?->seesAllLeads() ?? false), fn ($q) => $q->where('user_id', auth()->id()))
            ->latest('id')->limit(30)->get();

        if ($batches->isEmpty()) {
            return new HtmlString('<span style="color:var(--gray-500)">Belum ada cetak label.</span>');
        }

        $rows = $batches->map(fn (LabelBatch $b) => '<tr><td style="padding:.3rem .5rem">'.e($b->created_at->timezone($tz)->format('d M Y H:i')).'</td>'
            .'<td style="padding:.3rem .5rem">'.e($b->count).' label'.($b->packing_list ? ' + daftar' : '').'</td>'
            .'<td style="padding:.3rem .5rem">'.e($b->user?->name ?? 'Otomatis').'</td>'
            .'<td style="padding:.3rem .5rem">'.($b->available() ? '<a href="'.e(LabelSheet::link($tenant, $b->file)).'" target="_blank" style="text-decoration:underline">Unduh</a>' : '<span style="color:var(--gray-500)">sudah dihapus</span>').'</td></tr>')
            ->implode('');

        return new HtmlString('<table style="width:100%;font-size:.875rem"><thead><tr style="text-align:left"><th style="padding:.3rem .5rem">Waktu</th><th style="padding:.3rem .5rem">Jumlah</th><th style="padding:.3rem .5rem">Oleh</th><th></th></tr></thead><tbody>'.$rows.'</tbody></table>');
    }
}
