<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Filament\Concerns\InSettingsAndTools;
use App\Models\AffiliateOffer;
use App\Models\AffiliateProgram;
use App\Models\Store;
use App\Store\Affiliates\BuyerOffers;
use App\Store\Affiliates\OfferSettings;
use App\Support\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * Afiliasi > Tawaran ke pembeli (Prompt BA): the agency's switch "Tawarkan afiliasi ke pembeli" (off by default),
 * days after delivery, daily limit, the text, and the summary (sent, joined, stopped, failed). The commission numbers
 * in the text come from the programme's saved settings when each message goes. See App\Store\Affiliates\BuyerOffers.
 */
class AffiliateOfferPage extends Page
{
    use InSettingsAndTools;

    protected string $view = 'filament.pages.affiliate-offer';

    protected static ?string $slug = 'afiliasi-tawaran';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftEllipsis;

    protected static ?string $navigationLabel = 'Tawaran afiliasi ke pembeli';

    protected static ?string $title = 'Tawarkan afiliasi ke pembeli';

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
        $this->form->fill(AffiliateProgram::current()->offer()->toArray());
    }

    public function programLive(): bool
    {
        return AffiliateProgram::live() !== null;
    }

    /** @return array{sent: int, joined: int, stopped: int, failed: int, today: int} */
    public function stats(): array
    {
        return BuyerOffers::stats();
    }

    /** @return Collection<int, AffiliateOffer> the latest offers, without number or text */
    public function latest(): Collection
    {
        return AffiliateOffer::query()->with('lead:id,name')->latest('id')->limit(20)->get();
    }

    public function preview(): string
    {
        $program = AffiliateProgram::current();
        $offer = OfferSettings::of(tap(clone $program, fn ($p) => $p->offer = ['text' => (string) ($this->data['text'] ?? '')]));

        return BuyerOffers::range($program->settings()) === null
            ? 'Simpan komisi produk di Pengaturan program dulu: tanpa angka komisi, tidak ada tawaran yang dikirim.'
            : app(BuyerOffers::class)->text($program, $offer, null);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Saklar')->schema([
                Text::make(fn () => new HtmlString($this->programLive()
                    ? 'Program afiliasi aktif. Pesan dikirim Senin–Sabtu pukul 08.00–20.00, satu per satu dengan jeda, hanya lewat nomor gateway yang tersambung.'
                    : '<strong>Program afiliasi belum aktif.</strong> Selama program mati atau angkanya belum disimpan, tidak ada tawaran yang dikirim.')),
                Toggle::make('enabled')->label('Tawarkan afiliasi ke pembeli')
                    ->helperText('Sekali per nomor, untuk pembeli dengan paket diterima tanpa retur, gagal antar, keluhan, atau chat yang sedang ditangani CS. Tidak membuat lead baru dan tidak memindah tahap.'),
            ]),
            Section::make('Waktu dan jumlah')->columns(2)->schema([
                TextInput::make('days_after')->label('Kirim setelah paket diterima')->numeric()->integer()->minValue(1)->maxValue(OfferSettings::MAX_DAYS_AFTER)->suffix('hari')->required(),
                TextInput::make('daily_limit')->label('Batas pesan per hari')->numeric()->integer()->minValue(1)->maxValue(OfferSettings::MAX_DAILY_LIMIT)->required()
                    ->helperText('Sisanya diteruskan hari berikutnya. Pembeli dengan paket diterima lebih dari '.OfferSettings::LOOKBACK_DAYS.' hari lalu tidak dikirimi.'),
            ]),
            Section::make('Isi pesan')->schema([
                Textarea::make('text')->hiddenLabel()->rows(11)->maxLength(1500)->required()->live(debounce: 600)
                    ->helperText('Variabel: {nama}, {komisi_terendah}, {komisi_tertinggi} (dari pengaturan program), {tautan} (halaman /afiliasi toko). Tanpa janji penghasilan dan tanpa tautan pendek.'),
                Text::make(fn () => new HtmlString('<strong>Contoh:</strong><br>'.nl2br(e($this->preview())))),
            ]),
        ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();

        if ($problems = OfferSettings::problems((string) ($state['text'] ?? ''))) {
            throw ValidationException::withMessages(['data.text' => implode(' ', $problems)]);
        }

        $program = AffiliateProgram::query()->firstOrNew();

        if (! $program->exists) {
            $program->forceFill(['enabled' => false, 'manual_approval' => false]);
        }

        $program->forceFill(['offer' => OfferSettings::clean($state, $program)])->save();
        $this->form->fill($program->offer()->toArray());

        Notification::make()->title('Tawaran afiliasi disimpan')
            ->body($program->offer()->enabled && ! $this->programLive() ? 'Saklar nyala, tetapi tidak ada pesan terkirim sampai program afiliasi aktif.' : null)
            ->success()->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('program')->label('Pengaturan program')->color('gray')->url(fn () => AffiliateSettingsPage::getUrl()),
            Action::make('save')->label('Simpan')->action('save'),
        ];
    }
}
