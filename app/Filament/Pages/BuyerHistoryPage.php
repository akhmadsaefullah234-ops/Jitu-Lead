<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Filament\Concerns\InSettingsAndTools;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Support\ShipmentActions;
use App\Models\BuyerRiskOverride;
use App\Shipping\Buyers\BuyerHistory;
use App\Shipping\Buyers\BuyerHistoryExport;
use App\Shipping\Buyers\BuyerRisk;
use App\Shipping\Buyers\BuyerRow;
use App\Shipping\Buyers\RiskAssessment;
use App\Support\Audit;
use App\Support\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Url;

/**
 * "Riwayat Pembeli" (Prompt W, admins of a shop with shipping): every buyer of the agency, grouped by what happened
 * to their parcels (App\Shipping\Buyers\BuyerHistory), with their delivery-risk level (BuyerRisk). Read live; one
 * .xlsx download (BuyerHistoryExport) that is logged. Admins can correct or remove a buyer's level (logged).
 */
class BuyerHistoryPage extends Page implements HasTable
{
    use InSettingsAndTools;
    use InteractsWithTable;

    protected string $view = 'filament.pages.buyer-history';

    protected static ?string $slug = 'riwayat-pembeli';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $navigationLabel = 'Riwayat Pembeli';

    protected static ?string $title = 'Riwayat Pembeli';

    // Opened from Pengiriman and "Pengaturan & Alat", not from the sidebar.
    protected static bool $shouldRegisterNavigation = false;

    #[Url]
    public string $group = 'all';

    /** @var Collection<int, BuyerRow>|null */
    private ?Collection $rows = null;

    /** @var array<int, RiskAssessment>|null by latest lead id */
    private ?array $risks = null;

    public static function canAccess(): bool
    {
        return app(CurrentTenant::class)->roleOf(auth()->user()) === Role::Admin && ShipmentActions::available();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('download')->label('Unduh Excel')->icon(Heroicon::OutlinedArrowDownTray)
                ->modalHeading('Unduh riwayat pembeli')
                ->modalDescription('Satu berkas .xlsx berisi data pribadi pembeli (nama, nomor HP, alamat). Unduhan dicatat di log audit. Simpan dengan aman dan jangan dibagikan ke luar agensi.')
                ->modalSubmitActionLabel('Unduh')
                ->action(fn () => $this->download()),
        ];
    }

    public function download(): mixed
    {
        $tenant = app(CurrentTenant::class)->get();
        $key = 'buyer-history-export:'.$tenant->getKey().':'.auth()->id();

        if (RateLimiter::tooManyAttempts($key, 10)) {
            Notification::make()->title('Terlalu sering')->body('Unduhan dibatasi 10 kali per jam.')->warning()->send();

            return null;
        }

        RateLimiter::hit($key, 3600);
        $rows = $this->rows();
        $file = app(BuyerHistoryExport::class)->write($rows, $this->risks());
        Audit::log('buyer_history.export', 'Unduh riwayat pembeli ('.$rows->count().' pembeli)', ['rows' => $rows->count()]);

        return response()->download($file, 'riwayat-pembeli-'.$tenant->slug.'-'.now()->format('Ymd-His').'.xlsx')->deleteFileAfterSend();
    }

    /** @return array<string, string> group key => "Label (N)" */
    public function groupTabs(): array
    {
        $counts = $this->rows()->countBy('group');

        return ['all' => 'Semua ('.$this->rows()->count().')'] + collect(BuyerHistory::GROUPS)->map(fn ($label, $key) => $label.' ('.($counts[$key] ?? 0).')')->all();
    }

    /** @return Collection<int, BuyerRow> */
    public function rows(): Collection
    {
        return $this->rows ??= BuyerHistory::rows();
    }

    /** @return array<int, RiskAssessment> */
    public function risks(): array
    {
        if ($this->risks === null) {
            BuyerRisk::flush();
            $this->risks = [];
            $overrides = BuyerRiskOverride::query()->with('user:id,name')->get()->keyBy('phone');

            foreach ($this->rows() as $row) {
                $this->risks[$row->latestLead->getKey()] = BuyerRisk::assess($row->latestLead, $row->shipments, $overrides->get((string) $row->phone));
            }
        }

        return $this->risks;
    }

    public function table(Table $table): Table
    {
        $rp = fn (int $v) => 'Rp'.number_format($v, 0, ',', '.');
        $tz = BuyerHistory::tz();

        return $table
            ->records(function (?string $search, int $page, int $recordsPerPage) use ($rp, $tz) {
                $rows = $this->rows()
                    ->when($this->group !== 'all', fn ($c) => $c->where('group', $this->group))
                    ->when(filled($search), fn ($c) => $c->filter(fn (BuyerRow $r) => str_contains(mb_strtolower($r->name.' '.$r->phone.' '.$r->area()), mb_strtolower((string) $search))
                        || str_contains((string) $r->phone, preg_replace('/^0/', '62', preg_replace('/\D+/', '', (string) $search)) ?: '~')))
                    ->values();
                $risks = $this->risks();

                $items = $rows->forPage($page, $recordsPerPage)->map(function (BuyerRow $r) use ($risks, $rp, $tz) {
                    $risk = $risks[$r->latestLead->getKey()] ?? null;

                    return [
                        '__key' => (string) $r->latestLead->getKey(), 'lead_id' => $r->latestLead->getKey(), 'name' => $r->name, 'phone' => $r->phone, 'group' => $r->groupLabel(),
                        'parcels' => $r->parcels, 'delivered' => $r->delivered, 'returned' => $r->returned, 'failed' => $r->failedAttempts,
                        'value' => $rp($r->deliveredValue), 'area' => $r->area() ?: '-', 'address' => $r->address, 'courier' => $r->courier ?? '-',
                        'reasons' => $r->returnReasons === [] ? '-' : implode('; ', $r->returnReasons),
                        'last' => $r->lastAt?->timezone($tz)->translatedFormat('d M Y'),
                        'risk' => $risk?->label(), 'risk_color' => $risk?->color() ?? 'gray', 'risk_details' => $risk?->details() ?: null,
                        'overridden' => $risk?->override !== null,
                    ];
                })->values()->all();

                return new LengthAwarePaginator($items, $rows->count(), $recordsPerPage, $page);
            })
            ->searchable()
            ->columns([
                TextColumn::make('name')->label('Pembeli')->weight('bold')->description(fn (array $record) => $record['phone'])
                    ->url(fn (array $record) => LeadResource::getUrl('edit', ['record' => $record['lead_id']])),
                TextColumn::make('group')->label('Kelompok')->badge()->color(fn (array $record) => match ($record['group']) {
                    BuyerHistory::GROUPS[BuyerHistory::SUCCESS] => 'success', BuyerHistory::GROUPS[BuyerHistory::RETURNED] => 'danger',
                    BuyerHistory::GROUPS[BuyerHistory::PROCESS] => 'warning', default => 'gray',
                }),
                TextColumn::make('risk')->label('Riwayat kirim')->badge()->color(fn (array $record) => $record['risk_color'])
                    ->tooltip(fn (array $record) => $record['risk_details'])->placeholder('-')
                    ->description(fn (array $record) => $record['overridden'] ? 'dikoreksi admin' : null),
                TextColumn::make('parcels')->label('Paket'),
                TextColumn::make('delivered')->label('Diterima'),
                TextColumn::make('returned')->label('Retur')->color(fn (array $record) => $record['returned'] > 0 ? 'danger' : null),
                TextColumn::make('failed')->label('Gagal antar'),
                TextColumn::make('value')->label('Nilai diterima'),
                TextColumn::make('area')->label('Kecamatan')->description(fn (array $record) => $record['address'] ?: null)->wrap(),
                TextColumn::make('courier')->label('Kurir'),
                TextColumn::make('reasons')->label('Alasan retur')->wrap(),
                TextColumn::make('last')->label('Terakhir'),
            ])
            ->recordActions([
                Action::make('correct')->label('Koreksi penilaian')->icon(Heroicon::OutlinedPencilSquare)->color('gray')
                    ->visible(fn (array $record) => filled($record['phone']))
                    ->modalHeading(fn (array $record) => 'Koreksi penilaian '.$record['name'])
                    ->modalDescription('Penilaian hanya terlihat oleh tim agensi Anda; pembeli dan AI tidak pernah melihatnya. Koreksi dicatat di log audit.')
                    ->schema([
                        Select::make('level')->label('Penilaian')->required()->options(['auto' => 'Ikuti riwayat kiriman (hapus koreksi)', 'none' => 'Hapus penilaian'] + BuyerRisk::LABELS),
                        TextInput::make('note')->label('Alasan koreksi')->maxLength(500),
                    ])
                    ->action(fn (array $record, array $data) => $this->correct((string) $record['phone'], $record['name'], $data)),
            ])
            ->paginated([25, 50, 100])
            ->emptyStateHeading('Belum ada pembeli di kelompok ini');
    }

    public function correct(string $phone, string $name, array $data): void
    {
        $level = $data['level'] ?? 'auto';

        if ($level === 'auto') {
            BuyerRiskOverride::query()->where('phone', $phone)->delete();
        } else {
            BuyerRiskOverride::query()->updateOrCreate(['phone' => $phone], [
                'level' => array_key_exists($level, BuyerRisk::LABELS) ? $level : null, 'note' => $data['note'] ?? null, 'user_id' => auth()->id(),
            ]);
        }

        Audit::log('buyer_risk.correct', 'Koreksi penilaian pembeli '.$name.': '.($level === 'auto' ? 'ikuti riwayat' : (BuyerRisk::LABELS[$level] ?? 'dihapus')),
            ['phone' => $phone, 'level' => $level, 'note' => $data['note'] ?? null]);
        $this->risks = null;
        Notification::make()->title('Penilaian disimpan')->success()->send();
    }

    public function updatedGroup(): void
    {
        $this->resetPage();
    }
}
