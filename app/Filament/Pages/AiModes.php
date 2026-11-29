<?php

namespace App\Filament\Pages;

use App\Ai\AiSettings;
use App\Ai\AnthropicClient;
use App\Ai\AutoGate;
use App\Enums\Role;
use App\Filament\Concerns\InSettingsAndTools;
use App\Models\WaChannel;
use App\Support\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/**
 * The switch between manual and AI, one per WhatsApp number.
 */
class AiModes extends Page implements HasTable
{
    use InSettingsAndTools;
    use InteractsWithTable;

    protected string $view = 'filament.pages.ai-modes';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPower;

    protected static ?string $navigationLabel = 'Mode AI';

    protected static ?string $title = 'Siapa yang membalas chat';

    // Opened from "Pengaturan & Alat" (App\Filament\Support\SettingsCatalog), not from the sidebar.
    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 0;

    public static function canAccess(): bool
    {
        return app(CurrentTenant::class)->roleOf(auth()->user()) === Role::Admin;
    }

    public function aiConfigured(): bool
    {
        return app(AnthropicClient::class)->configured();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('raiseToAuto')->label('Naikkan ke Auto')->icon(Heroicon::OutlinedRocketLaunch)
                ->visible(fn () => AutoGate::locked(app(CurrentTenant::class)->get()))
                ->disabled(fn () => AutoGate::missing() !== [])
                ->tooltip(fn () => AutoGate::missing() !== [] ? 'Belum siap: '.implode(' ', AutoGate::missing()) : null)
                ->requiresConfirmation()
                ->modalHeading('Naikkan AI ke mode otomatis?')
                ->modalDescription('Nomor yang sekarang "AI menyiapkan, agen yang kirim" akan dibalas AI secara otomatis. Chat yang tidak ada jawabannya di pengetahuan tetap diserahkan ke agen. Mode tiap nomor tetap bisa diganti di tabel ini.')
                ->action(function () {
                    $count = AutoGate::open(app(CurrentTenant::class)->get());
                    Notification::make()->title('AI membalas otomatis')->body($count.' nomor dinaikkan ke Auto.')->success()->send();
                }),
        ];
    }

    /** "Konfirmasi ulang sebelum closing COD" is offered to shops only (App\Ai\CodCheck). */
    public function offersCodCheck(): bool
    {
        return app(CurrentTenant::class)->get()?->industry()->key === 'retail';
    }

    public function codCheckOn(): bool
    {
        return AiSettings::of(app(CurrentTenant::class)->get())->codCheck();
    }

    /** The switch for this agency only: the other agencies keep their own choice (off unless they turn it on). */
    public function codCheckAction(): Action
    {
        return Action::make('codCheck')
            ->label(fn () => $this->codCheckOn() ? 'Matikan' : 'Nyalakan')
            ->color(fn () => $this->codCheckOn() ? 'gray' : 'primary')
            ->visible(fn () => $this->offersCodCheck())
            ->requiresConfirmation()
            ->modalHeading(fn () => $this->codCheckOn() ? 'Matikan konfirmasi ulang COD?' : 'Nyalakan konfirmasi ulang sebelum closing COD?')
            ->modalDescription(fn () => $this->codCheckOn()
                ? 'AI kembali mencatat pesanan COD begitu pembeli memilih COD atau membalas OK atas rincian, seperti sebelumnya.'
                : 'Setelah pembeli memilih COD, sistem mengirim pesan konfirmasi pesanan (rincian, alamat, total). Pesanan baru dicatat, lead pindah tahap, dan event Purchase terkirim setelah pembeli membalas OK atau SESUAI atas pesan itu. Pesanan transfer tidak berubah.')
            ->action(function () {
                $tenant = app(CurrentTenant::class)->get();
                $on = ! AiSettings::of($tenant)->codCheck();
                $tenant->forceFill(['ai_settings' => array_merge((array) $tenant->ai_settings, ['cod_check' => $on])])->save();
                Notification::make()->title($on ? 'Konfirmasi ulang COD dinyalakan' : 'Konfirmasi ulang COD dimatikan')->success()->send();
            });
    }

    /** Why Auto is not offered yet, for the page; null once it is. */
    public function gateNote(): ?string
    {
        if (! AutoGate::locked(app(CurrentTenant::class)->get())) {
            return null;
        }

        $missing = AutoGate::missing();

        return 'Agensi baru dimulai dengan AI menyiapkan draf: agen memeriksa dan mengirim. Pilihan "AI membalas otomatis" terbuka lewat tombol Naikkan ke Auto'
            .($missing === [] ? ', yang sudah bisa dipakai.' : ' setelah data berikut lengkap: '.implode(' ', $missing));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => WaChannel::query())
            ->defaultSort('position')
            ->paginated(false)
            ->emptyStateHeading('Belum ada nomor WhatsApp')
            ->emptyStateDescription('Hubungkan nomor di Pengaturan & Alat > Koneksi WhatsApp, lalu atur mode AI-nya di sini.')
            ->columns([
                TextColumn::make('name')->label('Nomor')->weight('bold')->description(fn (WaChannel $r) => $r->phone),
                TextColumn::make('type')->label('Jenis')->badge(),
                TextColumn::make('status')->label('Status')->badge()->color(fn ($state) => $state->getColor()),
                // A new property agency picks Auto only after "Naikkan ke Auto" (AutoGate).
                SelectColumn::make('ai_mode')->label('Pembalas')->options(fn () => AutoGate::options(app(CurrentTenant::class)->get()))->selectablePlaceholder(false),
            ]);
    }
}
