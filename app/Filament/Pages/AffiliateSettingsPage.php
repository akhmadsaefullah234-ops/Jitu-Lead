<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Filament\Concerns\InSettingsAndTools;
use App\Filament\Resources\Affiliates\AffiliateResource;
use App\Models\AffiliateProgram;
use App\Models\Property;
use App\Models\Store;
use App\Store\Affiliates\ProgramSettings;
use App\Support\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * Afiliasi > Pengaturan program (Prompt AY). Every number of the programme is the owner's: commission per product,
 * tiers, bonuses, buyer discount, minimum payout, holding days, free sample. The form starts with the proposal of
 * Prompt AY, but nothing is paid from it until the owner saves; the switch stays locked until then. Saving changes
 * only orders made afterwards: each order keeps the commission it was made with.
 */
class AffiliateSettingsPage extends Page
{
    use InSettingsAndTools;

    protected string $view = 'filament.pages.affiliate-settings';

    protected static ?string $slug = 'afiliasi-pengaturan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    protected static ?string $navigationLabel = 'Afiliasi';

    protected static ?string $title = 'Pengaturan program afiliasi';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return app(CurrentTenant::class)->roleOf(auth()->user()) === Role::Admin && (bool) Store::current()?->enabled;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->form->fill(AffiliateProgram::current()->settings()->formState());
    }

    public function configured(): bool
    {
        return AffiliateProgram::current()->configured_at !== null;
    }

    public function form(Schema $schema): Schema
    {
        $rp = fn (string $name, string $label) => TextInput::make($name)->label($label)->numeric()->integer()->minValue(0)->maxValue(10000000)->prefix('Rp')->required();

        return $schema->statePath('data')->components([
            Section::make('Program')->schema([
                Text::make(fn () => new HtmlString($this->configured()
                    ? 'Angka program sudah disimpan. Perubahan hanya berlaku untuk pesanan berikutnya; komisi pesanan lama tidak berubah.'
                    : '<strong>Angka di bawah masih usulan.</strong> Periksa lalu klik Simpan. Program baru bisa dinyalakan setelah angkanya disimpan.')),
                Toggle::make('enabled')->label('Program afiliasi aktif')->disabled(fn () => ! $this->configured())
                    ->helperText(fn () => $this->configured() ? 'Halaman /afiliasi tampil di toko dan tautan afiliasi mulai dihitung.' : 'Simpan angka program dulu.'),
                Toggle::make('manual_approval')->label('Setujui pendaftar secara manual')
                    ->helperText('Mati: pendaftar dengan nomor terverifikasi langsung aktif (kecuali ada tanda penyalahgunaan). Nyala: menunggu Anda aktifkan.'),
            ]),
            Section::make('Komisi per paket diterima')->schema([
                Repeater::make('commissions')->hiddenLabel()->addActionLabel('Tambah produk')->columns(2)->schema([
                    Select::make('property_id')->label('Produk')->required()->searchable()
                        ->options(fn () => Property::query()->where('store_visible', true)->orderBy('name')->pluck('name', 'id')->all())->distinct(),
                    $rp('amount', 'Komisi per paket'),
                ])->defaultItems(0),
                Text::make('Hanya produk di daftar ini yang memberi komisi. Komisi + tambahan tingkat tertinggi per paket maksimal Rp'.number_format((int) config('store.affiliates.max_per_package'), 0, ',', '.').' (batas biaya iklan per closing).'),
            ]),
            Section::make('Tingkat bulanan')->description('Dari jumlah paket diterima dalam satu bulan kalender; berlaku untuk semua paket bulan itu.')->schema([
                Repeater::make('tiers')->hiddenLabel()->addActionLabel('Tambah tingkat')->columns(3)->minItems(1)->maxItems(8)->schema([
                    TextInput::make('name')->label('Nama')->required()->maxLength(30),
                    TextInput::make('min')->label('Mulai dari (paket)')->numeric()->integer()->minValue(0)->required(),
                    $rp('extra', 'Tambahan per paket'),
                ]),
            ]),
            Section::make('Bonus, potongan, dan pembayaran')->columns(2)->schema([
                $rp('first_sale_bonus', 'Bonus penjualan pertama')->helperText('0 = tanpa bonus.'),
                $rp('buyer_discount', 'Potongan pembeli lewat tautan')->helperText('0 = mati. Mengurangi harga, bukan komisi.'),
                TextInput::make('monthly_bonus_packages')->label('Bonus bulanan: jumlah paket')->numeric()->integer()->minValue(0)->required()->helperText('0 = tanpa bonus bulanan.'),
                $rp('monthly_bonus_amount', 'Bonus bulanan: jumlah'),
                $rp('min_payout', 'Minimal pembayaran'),
                TextInput::make('payout_day')->label('Hari pembayaran')->maxLength(20)->required(),
                TextInput::make('hold_days')->label('Masa tahan retur')->numeric()->integer()->minValue(0)->maxValue(60)->suffix('hari')->required(),
                TextInput::make('sample_after')->label('Paket contoh gratis setelah')->numeric()->integer()->minValue(0)->suffix('penjualan diterima')->required()->helperText('0 = tanpa paket contoh.'),
                Textarea::make('captions')->label('Contoh caption untuk afiliasi')->rows(5)->maxLength(3000)->columnSpanFull()
                    ->helperText('Pisahkan tiap caption dengan baris kosong. {link} diganti tautan afiliasi.'),
            ]),
        ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $commissions = array_values(array_map(fn ($r) => ['property_id' => (int) $r['property_id'], 'amount' => (int) $r['amount']], array_filter((array) ($state['commissions'] ?? []), fn ($r) => filled($r['property_id'] ?? null))));
        $tiers = ProgramSettings::cleanTiers((array) ($state['tiers'] ?? []));
        $max = (int) config('store.affiliates.max_per_package', 80000);
        $topExtra = $tiers === [] ? 0 : max(array_column($tiers, 'extra'));

        if ($tiers === [] || $tiers[0]['min'] !== 0) {
            throw ValidationException::withMessages(['data.tiers' => 'Tingkat pertama harus mulai dari 0 paket.']);
        }

        if (count(array_unique(array_column($tiers, 'min'))) !== count($tiers)) {
            throw ValidationException::withMessages(['data.tiers' => 'Setiap tingkat harus mulai dari jumlah paket yang berbeda.']);
        }

        foreach ($commissions as $row) {
            if ($max < $row['amount'] + $topExtra) {
                throw ValidationException::withMessages(['data.commissions' => 'Komisi + tambahan tingkat tertinggi melebihi Rp'.number_format($max, 0, ',', '.').' per paket.']);
            }
        }

        $program = AffiliateProgram::query()->firstOrNew();
        $wasLive = $program->exists && $program->enabled && $program->configured_at !== null;
        $configured = $program->configured_at !== null;
        $program->forceFill([
            'settings' => [
                'commissions' => $commissions, 'tiers' => $tiers,
                'first_sale_bonus' => (int) $state['first_sale_bonus'], 'monthly_bonus_packages' => (int) $state['monthly_bonus_packages'],
                'monthly_bonus_amount' => (int) $state['monthly_bonus_amount'], 'buyer_discount' => (int) $state['buyer_discount'],
                'min_payout' => (int) $state['min_payout'], 'hold_days' => (int) $state['hold_days'], 'sample_after' => (int) $state['sample_after'],
                'payout_day' => trim((string) $state['payout_day']), 'captions' => trim((string) ($state['captions'] ?? '')),
            ],
            // The switch counts only once the numbers were saved before (the toggle is locked until then).
            'enabled' => $configured && (bool) ($state['enabled'] ?? false),
            'manual_approval' => (bool) ($state['manual_approval'] ?? false),
            'configured_at' => $program->configured_at ?? now(), 'configured_by' => auth()->id(),
        ])->save();

        $this->form->fill(AffiliateProgram::current()->settings()->formState());

        Notification::make()->title($configured ? 'Pengaturan afiliasi disimpan' : 'Angka program disimpan. Sekarang program bisa dinyalakan.')
            ->body(! $wasLive && $program->enabled ? 'Program afiliasi aktif di toko.' : null)->success()->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('members')->label('Daftar afiliasi')->color('gray')->url(fn () => AffiliateResource::getUrl()),
            Action::make('offer')->label('Tawaran ke pembeli')->color('gray')->url(fn () => AffiliateOfferPage::getUrl()),
            Action::make('save')->label('Simpan')->action('save'),
        ];
    }
}
