<?php

namespace App\Filament\Resources\Shipments\Pages;

use App\Filament\Pages\BuyerHistoryPage;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Filament\Support\PaymentReceivedAction;
use App\Models\LabelBatch;
use App\Models\Shipment;
use App\Shipping\Buyers\SafeSheet;
use App\Shipping\Shipments\HandoverSheet;
use App\Shipping\Shipments\LabelSheet;
use App\Shipping\Shipments\ShippingTasks;
use App\Support\CurrentTenant;
use App\Support\Period;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListShipments extends ListRecords
{
    protected static string $resource = ShipmentResource::class;

    /**
     * Summary cards (Prompt BB): each a tab of Shipment::scopeTab, clicked to filter the table. Problem cards turn
     * red when above 0. Only statuses the parcels really have; no new status.
     */
    public const CARDS = [
        'all' => 'Total',
        'needs_awb' => 'Perlu resi / gagal buat resi',
        'unprinted' => 'Belum dicetak',
        'printed' => 'Menunggu dijemput',
        'pickup_failed' => 'Gagal dijemput',
        'shipping' => 'Sedang dikirim',
        'out_for_delivery' => 'Diantar ke penerima',
        'delivery_failed' => 'Gagal antar',
        'done' => 'Terkirim',
        'returns' => 'Retur',
    ];

    /** Cards shown only while they hold parcels (or are open): the older tabs keep working. */
    public const EXTRA_CARDS = [
        'balance' => 'Menunggu saldo',
        'action' => 'Perlu tindakan',
        'cancelled' => 'Dibatalkan',
        'awaiting' => 'Menunggu resi',
        'transit' => 'Dalam perjalanan',
        'returning' => 'Retur ke gudang',
    ];

    /** Extra cards shown whenever they hold parcels; the others (subsets of a card) only while open. */
    public const EXTRA_WHEN_FILLED = ['balance', 'action', 'cancelled'];

    public const ALERT_CARDS = ['pickup_failed', 'delivery_failed', 'returns', 'action', 'returning'];

    /** The short tabs under the cards. */
    public const GROUPS = ['all' => 'Semua', 'ongoing' => 'Berlangsung', 'finished' => 'Selesai'];

    /** Kendala pengiriman (tab Gagal antar): "butuh" = no CS follow-up noted yet, "selesai" = noted. */
    public const KENDALA = ['butuh' => 'Butuh instruksi', 'selesai' => 'Sudah ditindaklanjuti'];

    /** Period of the cards and the table (App\Support\Period, by the resi date); 30 days unless chosen. */
    #[Url]
    public ?string $periode = null;

    #[Url]
    public ?string $dari = null;

    #[Url]
    public ?string $sampai = null;

    #[Url]
    public ?string $kendala = null;

    /** "Min. 2x percobaan antar" (tab Gagal antar). */
    #[Url(as: 'min2')]
    public bool $minTwoAttempts = false;

    /** @var array<string, int>|null */
    private ?array $countsCache = null;

    public function mount(): void
    {
        parent::mount();

        if (! request()->hasAny(['periode', 'dari', 'sampai'])) {
            ['periode' => $this->periode, 'dari' => $this->dari, 'sampai' => $this->sampai] = Period::remembered('kiriman');
        }

        $this->periode ??= '30d';
        $this->periodForm->fill(['periode' => $this->periode, 'dari' => $this->dari, 'sampai' => $this->sampai]);
    }

    public function updated(string $name): void
    {
        if (in_array($name, ['periode', 'dari', 'sampai'], true)) {
            Period::remember('kiriman', $this->periode, $this->dari, $this->sampai);
            $this->resetPage();
        }

        if (in_array($name, ['kendala', 'minTwoAttempts'], true)) {
            $this->resetPage();
        }
    }

    public function periodForm(Schema $schema): Schema
    {
        return $schema->components(Period::fields(all: true));
    }

    public function period(): ?Period
    {
        return Period::optional($this->periode, $this->dari, $this->sampai);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('periodForm'),
            View::make('filament.shipments.overview')->viewData(fn () => $this->overview()),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
            EmbeddedTable::make(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
        ]);
    }

    public function getTabs(): array
    {
        $tabs = [];

        foreach (array_keys(Shipment::TABS + self::CARDS + self::EXTRA_CARDS + self::GROUPS) as $key) {
            $label = Shipment::TABS[$key] ?? self::CARDS[$key] ?? self::EXTRA_CARDS[$key] ?? self::GROUPS[$key];
            $count = $this->counts()[$key] ?? 0;
            // The cards show these numbers; the tab keeps them too (and its colour) for anything that reads the tabs.
            // Unprinted: oldest first, the order they are printed in; failed pickups and deliveries: the oldest failure first; the others newest first.
            $tabs[$key] = Tab::make($label)->badge($count ?: null)->badgeColor(match ($key) {
                'action', 'pickup_failed', 'delivery_failed', 'returns', 'returning' => 'danger', 'unprinted', 'balance' => 'warning', default => 'gray'
            })
                ->modifyQueryUsing(fn (Builder $query) => match ($key) {
                    'pickup_failed' => $this->scoped($query->tab($key), $key)->oldestPickupFailure(),
                    'delivery_failed' => $this->scoped($query->tab($key), $key)->oldestDeliveryFailure(),
                    default => $this->scoped($query->tab($key), $key)->orderBy('created_at', $key === 'unprinted' ? 'asc' : 'desc'),
                });
        }

        return $tabs;
    }

    /** The period, and on "Gagal antar" the Kendala pengiriman choice. */
    public function scoped(Builder $query, string $tab): Builder
    {
        $this->period()?->apply($query, 'shipments.created_at');

        if ($tab !== 'delivery_failed') {
            return $query;
        }

        match ($this->kendala) {
            'butuh' => $query->whereNull('cs_outcome'),
            'selesai' => $query->whereNotNull('cs_outcome'),
            default => null,
        };

        if ($this->minTwoAttempts) {
            $ids = (clone $query)->reorder()->get(['shipments.id', 'shipments.events', 'shipments.status'])
                ->filter(fn (Shipment $s) => $s->deliveryAttempts() >= 2)->modelKeys();
            $query->whereIn('shipments.id', $ids);
        }

        return $query;
    }

    /** How many parcels each card and short tab holds, in the period. @return array<string, int> */
    public function counts(): array
    {
        if ($this->countsCache !== null) {
            return $this->countsCache;
        }

        $period = $this->period();
        $count = fn (Builder $q) => ($period ? $period->apply($q, 'shipments.created_at') : $q)->count();
        $counts = [];

        foreach (array_keys(self::CARDS + self::EXTRA_CARDS + self::GROUPS) as $key) {
            $counts[$key] = $count(ShipmentResource::getEloquentQuery()->tab($key));
        }

        foreach (array_keys(self::KENDALA) as $key) {
            $counts['kendala.'.$key] = $count(ShipmentResource::getEloquentQuery()->tab('delivery_failed')
                ->when($key === 'butuh', fn ($q) => $q->whereNull('cs_outcome'), fn ($q) => $q->whereNotNull('cs_outcome')));
        }

        return $this->countsCache = $counts;
    }

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $counts = $this->counts();
        $cards = collect(self::CARDS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])
            ->merge(collect(self::EXTRA_CARDS)->filter(fn ($label, $key) => $this->activeTab === $key || ($counts[$key] > 0 && in_array($key, self::EXTRA_WHEN_FILLED, true)))
                ->map(fn ($label, $key) => ['key' => $key, 'label' => $label]))
            ->map(fn (array $card) => $card + ['count' => $counts[$card['key']], 'alert' => in_array($card['key'], self::ALERT_CARDS, true) && $counts[$card['key']] > 0])
            ->values()->all();

        return [
            'cards' => $cards,
            'groups' => collect(self::GROUPS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'count' => $counts[$key]])->values()->all(),
            'active' => $this->activeTab,
            'tasks' => ShippingTasks::rows(),
            'kendala' => $this->activeTab === 'delivery_failed' ? collect(self::KENDALA)->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'count' => $counts['kendala.'.$key]])->values()->all() : null,
            'kendalaActive' => $this->kendala,
            'minTwo' => $this->minTwoAttempts,
        ];
    }

    /** "Pembayaran diterima" on a waiting transfer proof in Perlu ditindak (Prompt BC). */
    public function confirmPaymentAction(): Action
    {
        return PaymentReceivedAction::forList();
    }

    public function updatedActiveTab(): void
    {
        parent::updatedActiveTab();

        if ($this->activeTab !== 'delivery_failed') {
            $this->kendala = null;
            $this->minTwoAttempts = false;
        }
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
            ActionGroup::make([
                Action::make('exportCsv')->label('Laporan (CSV)')->icon(Heroicon::OutlinedTableCells)
                    ->action(fn () => $this->downloadCsv()),
                Action::make('handover')->label('Tanda terima serah paket')->icon(Heroicon::OutlinedClipboardDocumentCheck)
                    ->modalHeading('Tanda terima serah paket ke kurir')->modalSubmitActionLabel('Unduh PDF')
                    ->modalDescription('Daftar resi yang dibuat atau dicetak pada tanggal itu, dengan kolom paraf dan tanda tangan kurir. Tanpa nomor HP dan alamat pembeli.')
                    ->schema([
                        DatePicker::make('day')->label('Tanggal')->required()->default(fn () => now(Period::tenantTimezone())->toDateString()),
                        Select::make('courier')->label('Kurir')->placeholder('Semua kurir')
                            ->options(fn () => Shipment::query()->whereNotNull('courier')->distinct()->orderBy('courier')->pluck('courier', 'courier')->all()),
                    ])
                    ->action(fn (array $data) => $this->downloadHandover((string) $data['day'], $data['courier'] ?? null)),
            ])->label('Unduh')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')->button()
                ->tooltip('Label terpilih: centang baris lalu pilih Cetak label terpilih'),
            Action::make('buyers')->label('Riwayat Pembeli')->icon(Heroicon::OutlinedUserGroup)->color('gray')
                ->visible(fn () => BuyerHistoryPage::canAccess())->url(fn () => BuyerHistoryPage::getUrl()),
            Action::make('history')->label('Riwayat cetak')->icon(Heroicon::OutlinedClock)->color('gray')
                ->modalHeading('Riwayat cetak label')->modalSubmitAction(false)->modalCancelActionLabel('Tutup')
                ->schema([Text::make(fn () => $this->history())]),
        ];
    }

    /** The table as filtered, searched and sorted, as a CSV a spreadsheet opens (formula-safe cells). */
    public function downloadCsv(): StreamedResponse
    {
        $tz = Period::tenantTimezone();
        $rows = $this->getFilteredSortedTableQuery()->with(['lead:id,name,phone,variant,quantity,order_items,property_id,shipping_address,deal_value,shipping_cost', 'lead.property:id,name', 'printer:id,name'])
            ->limit(5000)->get();

        return response()->streamDownload(function () use ($rows, $tz) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\u{FEFF}");
            fputcsv($out, ['Tanggal resi', 'No. order', 'No. order penyedia', 'Resi', 'Kurir', 'Status', 'Penerima', 'No. HP', 'Alamat', 'Paket', 'Berat (gram)', 'Cara bayar', 'Nilai COD', 'Ongkir', 'Label dicetak']);

            foreach ($rows as $r) {
                fputcsv($out, array_map([SafeSheet::class, 'safe'], [
                    $r->created_at?->timezone($tz)->format('Y-m-d H:i'), $r->client_order_no, $r->provider_order_no, $r->awb, $r->courier,
                    ShipmentResource::status($r), $r->lead?->name, $r->lead?->phone, $r->lead?->shipping_address, ShipmentResource::items($r),
                    $r->weight_grams, $r->is_cod ? 'COD' : 'Transfer', $r->is_cod ? (int) $r->cod_amount : null, $r->price,
                    $r->printed_at?->timezone($tz)->format('Y-m-d H:i'),
                ]));
            }

            fclose($out);
        }, 'kiriman-'.now($tz)->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function downloadHandover(string $day, ?string $courier): StreamedResponse
    {
        $tenant = app(CurrentTenant::class)->get();
        $date = CarbonImmutable::parse($day, Period::tenantTimezone());
        $parcels = HandoverSheet::parcels(ShipmentResource::getEloquentQuery(), $date, $courier);
        $pdf = HandoverSheet::pdf($parcels, $tenant, $date, $courier);

        return response()->streamDownload(fn () => print ($pdf), 'tanda-terima-kurir-'.$date->format('Ymd').'.pdf', ['Content-Type' => 'application/pdf']);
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
