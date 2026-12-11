<?php

namespace App\Filament\Pages;

use App\Enums\MessageStatus;
use App\Enums\Role;
use App\Filament\Concerns\InSettingsAndTools;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\CustomerReview;
use App\Models\Lead;
use App\Models\MediaAsset;
use App\Models\Property;
use App\Reviews\ReviewCandidates;
use App\Reviews\ReviewSender;
use App\Reviews\ReviewSettings;
use App\Reviews\ReviewText;
use App\Support\CurrentTenant;
use App\WhatsApp\WhatsAppException;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;

/**
 * "Review Pelanggan" (Prompt AG, admins of a shop): buyers' reviews per product and variant. Candidates come from
 * chats on their own (App\Reviews\ReviewCandidates), from the Inbox ("Jadikan review") or an upload. An admin
 * approves each one and asks the buyer's permission (a message the admin can edit, sent only on click). Only
 * approved reviews the buyer allowed are ever sent, by CS from the Inbox, or by the AI when its own switch is on.
 * The menu shows only after the feature is switched on here (opened from Pengaturan & Alat before that).
 */
class CustomerReviews extends Page implements HasTable
{
    use InSettingsAndTools;
    use InteractsWithTable;

    protected string $view = 'filament.pages.customer-reviews';

    protected static ?string $slug = 'review-pelanggan';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    protected static ?string $navigationLabel = 'Review Pelanggan';

    protected static ?string $title = 'Review Pelanggan';

    protected static ?int $navigationSort = 9;

    /** Sidebar group (App\Providers\Filament\AppPanelProvider::navigationGroups). */
    protected static string|\UnitEnum|null $navigationGroup = 'Pemasaran';

    #[Url]
    public string $status = CustomerReview::CANDIDATE;

    public static function canAccess(): bool
    {
        return app(CurrentTenant::class)->roleOf(auth()->user()) === Role::Admin && ReviewSettings::forShop();
    }

    /** In the sidebar only once the agency switched the feature on. */
    public static function shouldRegisterNavigation(): bool
    {
        return ReviewSettings::enabled() && static::canAccess();
    }

    public function mount(): void
    {
        // Photos and videos still downloading when their message came in.
        CustomerReview::query()->whereIn('kind', [CustomerReview::PHOTO, CustomerReview::VIDEO])->whereNull('path')->where('source', '!=', 'upload')
            ->latest('id')->limit(30)->get()->each(fn (CustomerReview $r) => ReviewCandidates::copyFile($r));
    }

    /** @return array<string, string> */
    public function statusTabs(): array
    {
        $counts = CustomerReview::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return collect(CustomerReview::STATUSES)->map(fn ($label, $key) => $label.' ('.($counts[$key] ?? 0).')')->all();
    }

    protected function getHeaderActions(): array
    {
        $tenant = fn () => app(CurrentTenant::class)->get();

        return [
            Action::make('feature')
                ->label(fn () => ReviewSettings::enabled() ? 'Matikan Review Pelanggan' : 'Aktifkan Review Pelanggan')
                ->color(fn () => ReviewSettings::enabled() ? 'gray' : 'primary')
                ->requiresConfirmation()
                ->modalHeading(fn () => ReviewSettings::enabled() ? 'Matikan Review Pelanggan?' : 'Aktifkan Review Pelanggan?')
                ->modalDescription(fn () => ReviewSettings::enabled()
                    ? 'Menu disembunyikan, kandidat baru tidak dikumpulkan, dan tidak ada review yang bisa dikirim (CS maupun AI). Review yang ada tetap tersimpan.'
                    : 'Menu Review Pelanggan muncul, pujian dan foto dari pembeli yang paketnya sudah diterima dikumpulkan sebagai kandidat, dan CS bisa mengirim review yang sudah disetujui dan diizinkan pembeli dari Inbox. AI tetap tidak mengirim sampai saklar AI dinyalakan.')
                ->action(function () use ($tenant) {
                    ReviewSettings::set($tenant(), 'reviews', ! ReviewSettings::enabled());
                    Notification::make()->title(ReviewSettings::enabled($tenant()->refresh()) ? 'Review Pelanggan aktif' : 'Review Pelanggan dimatikan')->success()->send();
                }),
            Action::make('aiSwitch')
                ->label(fn () => ReviewSettings::aiSends() ? 'Matikan kiriman AI' : 'Izinkan AI mengirim review')
                ->color('gray')
                ->visible(fn () => ReviewSettings::enabled())
                ->requiresConfirmation()
                ->modalHeading(fn () => ReviewSettings::aiSends() ? 'AI berhenti mengirim review?' : 'Izinkan AI mengirim review?')
                ->modalDescription(fn () => ReviewSettings::aiSends()
                    ? 'AI tidak lagi mengirim review. CS tetap bisa mengirim dari Inbox.'
                    : 'Saat pembeli ragu ("ori kak?", "bahannya bagus?", "takut tidak sesuai", "ada testimoni?"), AI mengirim paling banyak 2 review yang cocok dengan produk dan warnanya, sekali per percakapan. Hanya review berstatus Disetujui dan diizinkan pembeli. AI tidak mengarang review atau angka kepuasan, tidak mengubah isi review, dan tidak membalas keluhan dengan review.')
                ->action(function () use ($tenant) {
                    ReviewSettings::set($tenant(), 'reviews_ai', ! ReviewSettings::aiSends());
                    Notification::make()->title(ReviewSettings::aiSends($tenant()->refresh()) ? 'AI boleh mengirim review' : 'Kiriman review oleh AI dimatikan')->success()->send();
                }),
            $this->addAction(),
        ];
    }

    private function addAction(): Action
    {
        return Action::make('add')->label('Tambah review')->icon(Heroicon::OutlinedPlus)
            ->modalHeading('Tambah review')
            ->modalDescription('Foto atau video dari pembeli, atau kutipan ulasannya. Pilih dari Pustaka media atau unggah. Nomor HP, alamat, dan resi di kutipan disembunyikan otomatis.')
            ->modalSubmitActionLabel('Simpan')
            ->schema([
                Select::make('property_id')->label('Produk')->required()->searchable()->options(fn () => Property::query()->orderBy('name')->pluck('name', 'id')->all()),
                TextInput::make('variant')->label('Varian / warna (opsional)')->maxLength(120),
                Select::make('kind')->label('Jenis')->required()->live()->default(CustomerReview::PHOTO)
                    ->options([CustomerReview::PHOTO => 'Foto', CustomerReview::VIDEO => 'Video', CustomerReview::QUOTE => 'Kutipan teks']),
                Select::make('asset_id')->label('Dari Pustaka media')->searchable()->live()
                    ->options(fn () => MediaAsset::query()->where('kind', 'file')->where('active', true)->orderBy('title')->get()
                        ->filter(fn (MediaAsset $a) => $a->whatsAppType() === 'image')->pluck('title', 'id')->all())
                    ->visible(fn ($get) => $get('kind') === CustomerReview::PHOTO)
                    ->helperText('Kosongkan bila ingin mengunggah file.'),
                FileUpload::make('upload')->label('Unggah file')->disk('local')->directory('reviews-upload')->visibility('private')
                    ->acceptedFileTypes(fn ($get) => $get('kind') === CustomerReview::VIDEO ? ['video/mp4', 'video/quicktime', 'video/webm'] : ['image/jpeg', 'image/png'])
                    ->maxSize(16 * 1024)->downloadable(false)->openable(false)
                    ->visible(fn ($get) => $get('kind') === CustomerReview::VIDEO || ($get('kind') === CustomerReview::PHOTO && blank($get('asset_id'))))
                    ->required(fn ($get) => $get('kind') === CustomerReview::VIDEO || ($get('kind') === CustomerReview::PHOTO && blank($get('asset_id')))),
                Textarea::make('quote')->label(fn ($get) => $get('kind') === CustomerReview::QUOTE ? 'Isi ulasan pembeli' : 'Keterangan dari pembeli (opsional)')->rows(3)->maxLength(1000)
                    ->required(fn ($get) => $get('kind') === CustomerReview::QUOTE),
                Select::make('lead_id')->label('Pembeli (opsional)')->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Lead::query()->where(fn ($q) => $q->where('name', 'ilike', '%'.$search.'%')->orWhere('phone', 'like', '%'.preg_replace('/\D+/', '', $search).'%'))
                        ->limit(20)->get()->mapWithKeys(fn (Lead $l) => [$l->getKey() => trim($l->name.' · '.$l->phone)])->all())
                    ->getOptionLabelUsing(fn ($value) => ($l = Lead::query()->find($value)) ? trim($l->name.' · '.$l->phone) : null)
                    ->helperText('Untuk meminta izin lewat WhatsApp dan menyembunyikan namanya di review.'),
                Toggle::make('permitted')->label('Pembeli sudah mengizinkan ulasannya ditampilkan')->default(false)
                    ->helperText('Nyalakan hanya bila pembeli sudah setuju (misalnya lewat chat). Tanpa izin, review tidak bisa dikirim.'),
            ])
            ->action(function (array $data) {
                $lead = filled($data['lead_id'] ?? null) ? Lead::query()->find($data['lead_id']) : null;
                $asset = filled($data['asset_id'] ?? null) ? MediaAsset::query()->find($data['asset_id']) : null;
                $upload = is_string($data['upload'] ?? null) ? $data['upload'] : null;
                $path = null;
                $disk = Storage::disk('local');
                $source = $asset?->path ?? $upload;

                if ($data['kind'] !== CustomerReview::QUOTE && is_string($source) && $disk->exists($source)) {
                    $path = 'reviews/'.app(CurrentTenant::class)->id().'/'.Str::uuid().'.'.(strtolower(pathinfo($source, PATHINFO_EXTENSION)) ?: 'jpg');
                    $disk->copy($source, $path);
                }

                if ($upload !== null) {
                    $disk->delete($upload);
                }

                if ($data['kind'] !== CustomerReview::QUOTE && $path === null) {
                    Notification::make()->title('File tidak ditemukan. Unggah ulang.')->danger()->send();

                    return;
                }

                CustomerReview::query()->create([
                    'lead_id' => $lead?->getKey(), 'property_id' => $data['property_id'], 'variant' => $data['variant'] ?? null, 'kind' => $data['kind'],
                    'path' => $path, 'original_name' => $path ? 'review.'.pathinfo($path, PATHINFO_EXTENSION) : null,
                    'quote' => filled($data['quote'] ?? null) ? ReviewText::mask((string) $data['quote'], $lead) : null,
                    'source' => 'upload', 'status' => CustomerReview::APPROVED, 'approved_by' => auth()->id(), 'approved_at' => now(),
                    'permission' => ($data['permitted'] ?? false) ? 'granted' : 'none', 'permission_at' => ($data['permitted'] ?? false) ? now() : null,
                    'created_by' => auth()->id(),
                ]);
                $this->status = CustomerReview::APPROVED;
                Notification::make()->title('Review disimpan sebagai Disetujui')->success()->send();
            });
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => CustomerReview::query()->with(['lead', 'product'])->where('status', $this->status))
            ->defaultSort('id', 'desc')
            ->emptyStateHeading(fn () => match ($this->status) {
                CustomerReview::CANDIDATE => ReviewSettings::enabled() ? 'Belum ada kandidat' : 'Review Pelanggan belum aktif',
                default => 'Belum ada review',
            })
            ->emptyStateDescription(fn () => $this->status === CustomerReview::CANDIDATE
                ? (ReviewSettings::enabled() ? 'Pujian, foto, atau video dari pembeli yang paketnya sudah diterima muncul di sini untuk Anda setujui.' : 'Klik "Aktifkan Review Pelanggan" agar kandidat dikumpulkan dari chat.')
                : null)
            ->columns([
                TextColumn::make('preview')->label('Review')->html()->state(fn (CustomerReview $r) => self::preview($r))->wrap(),
                TextColumn::make('product.name')->label('Produk')->description(fn (CustomerReview $r) => $r->variant)->placeholder('-')->wrap(),
                TextColumn::make('kind')->label('Jenis')->formatStateUsing(fn ($state) => CustomerReview::KINDS[$state] ?? $state)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('lead.name')->label('Pembeli')->placeholder('-')
                    ->url(fn (CustomerReview $r) => $r->lead ? LeadResource::getUrl('edit', ['record' => $r->lead]) : null),
                TextColumn::make('permission')->label('Izin pembeli')->badge()
                    ->formatStateUsing(fn ($state) => CustomerReview::PERMISSIONS[$state] ?? $state)
                    ->color(fn ($state) => match ($state) {
                        'granted' => 'success', 'requested' => 'warning', 'declined', 'revoked' => 'danger', default => 'gray'
                    }),
                TextColumn::make('source')->label('Asal')->formatStateUsing(fn ($state) => CustomerReview::SOURCES[$state] ?? $state)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Masuk')->since()->toggleable(),
            ])
            ->recordActions([
                Action::make('approve')->label('Setujui')->icon(Heroicon::OutlinedCheck)->color('success')
                    ->visible(fn (CustomerReview $r) => $r->status !== CustomerReview::APPROVED)
                    ->modalHeading('Setujui review')
                    ->modalDescription('Pastikan isinya pujian asli, bukan keluhan, label paket, bukti bayar, atau alamat. Review baru bisa dikirim setelah pembeli mengizinkan.')
                    ->fillForm(fn (CustomerReview $r) => ['property_id' => $r->property_id, 'variant' => $r->variant])
                    ->schema([
                        Select::make('property_id')->label('Produk')->required()->searchable()->options(fn () => Property::query()->orderBy('name')->pluck('name', 'id')->all()),
                        TextInput::make('variant')->label('Varian / warna (opsional)')->maxLength(120),
                    ])
                    ->modalSubmitActionLabel('Setujui')
                    ->action(function (CustomerReview $r, array $data) {
                        $r->forceFill(['property_id' => $data['property_id'], 'variant' => $data['variant'] ?: null, 'status' => CustomerReview::APPROVED, 'approved_by' => auth()->id(), 'approved_at' => now()])->save();
                        Notification::make()->title('Review disetujui')->body($r->permission === 'granted' ? null : 'Minta izin pembeli agar bisa dikirim.')->success()->send();
                    }),
                ActionGroup::make([
                    Action::make('reject')->label('Tolak')->icon(Heroicon::OutlinedXMark)->color('gray')
                        ->visible(fn (CustomerReview $r) => $r->status !== CustomerReview::REJECTED)
                        ->requiresConfirmation()->modalHeading('Tolak review ini?')->modalDescription('Review tidak akan pernah dikirim. Bisa disetujui lagi nanti.')
                        ->action(fn (CustomerReview $r) => $r->forceFill(['status' => CustomerReview::REJECTED])->save()),
                    Action::make('askPermission')->label('Minta izin')->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)->color('gray')
                        ->visible(fn (CustomerReview $r) => $r->lead !== null && $r->status !== CustomerReview::REJECTED && ! in_array($r->permission, ['granted', 'requested'], true))
                        ->modalHeading('Minta izin pembeli lewat WhatsApp')
                        ->modalDescription('Pesan ini baru dikirim saat Anda klik Kirim. Balasan YA dari pembeli mengizinkan, TIDAK menolak (dicatat otomatis).')
                        ->fillForm(fn (CustomerReview $r) => ['text' => ReviewSender::permissionText($r->lead, $r)])
                        ->schema([Textarea::make('text')->label('Pesan')->required()->rows(6)->maxLength(1000)])
                        ->modalSubmitActionLabel('Kirim')
                        ->action(function (CustomerReview $r, array $data) {
                            $same = CustomerReview::query()->where('lead_id', $r->lead_id)->where('status', '!=', CustomerReview::REJECTED)
                                ->whereIn('permission', ['none', 'declined', 'revoked'])->get();

                            try {
                                $message = app(ReviewSender::class)->requestPermission($r->lead, auth()->user(), (string) $data['text'], $same);
                            } catch (WhatsAppException $e) {
                                Notification::make()->title($e->getMessage())->danger()->send();

                                return;
                            }

                            $message->status === MessageStatus::Failed
                                ? Notification::make()->title('Pesan gagal terkirim')->body($message->error)->danger()->send()
                                : Notification::make()->title('Permintaan izin terkirim')->success()->send();
                        }),
                    Action::make('grant')->label('Izin sudah diberikan')->icon(Heroicon::OutlinedHandThumbUp)->color('gray')
                        ->visible(fn (CustomerReview $r) => $r->permission !== 'granted' && $r->status !== CustomerReview::REJECTED)
                        ->requiresConfirmation()->modalHeading('Pembeli sudah mengizinkan?')
                        ->modalDescription('Tandai hanya bila pembeli benar-benar setuju ulasannya ditampilkan (misalnya lewat chat atau telepon).')
                        ->action(fn (CustomerReview $r) => self::permission($r, 'granted')),
                    Action::make('revoke')->label('Cabut izin')->icon(Heroicon::OutlinedNoSymbol)->color('danger')
                        ->visible(fn (CustomerReview $r) => $r->permission === 'granted')
                        ->requiresConfirmation()->modalHeading('Cabut izin review ini?')->modalDescription('Review tidak akan dikirim lagi oleh CS maupun AI.')
                        ->action(fn (CustomerReview $r) => self::permission($r, 'revoked')),
                    Action::make('download')->label('Unduh')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                        ->visible(fn (CustomerReview $r) => filled($r->path))
                        ->url(fn (CustomerReview $r) => route('reviews.file', ['review' => $r->getKey(), 'unduh' => 1])),
                    Action::make('delete')->label('Hapus')->icon(Heroicon::OutlinedTrash)->color('danger')
                        ->requiresConfirmation()->modalHeading('Hapus review ini?')->modalDescription('Review dan filenya dihapus permanen.')
                        ->action(fn (CustomerReview $r) => $r->delete()),
                ])->label('Lainnya')->tooltip('Izin, unduh, tolak, hapus'),
            ]);
    }

    private static function permission(CustomerReview $review, string $state): void
    {
        $review->forceFill(['permission' => $state, 'permission_at' => now()])->save();
        $review->lead?->activities()->create(['user_id' => auth()->id(), 'type' => 'review_permission',
            'body' => auth()->user()->name.($state === 'granted' ? ' menandai pembeli mengizinkan reviewnya ditampilkan' : ' mencabut izin review pembeli'),
            'meta' => ['review_ids' => [$review->getKey()]]]);
        Notification::make()->title($state === 'granted' ? 'Izin dicatat' : 'Izin dicabut')->success()->send();
    }

    public static function preview(CustomerReview $r): HtmlString
    {
        $quote = filled($r->quote) ? '<div style="max-width:22rem;white-space:normal">“'.e(Str::limit((string) $r->quote, 220)).'”</div>' : '';
        $url = filled($r->path) ? e(route('reviews.file', ['review' => $r->getKey()])) : null;
        $media = match (true) {
            $url !== null && $r->kind === CustomerReview::VIDEO => '<video src="'.$url.'" preload="metadata" controls style="max-height:96px;max-width:160px;border-radius:6px"></video>',
            $url !== null => '<a href="'.$url.'" target="_blank" rel="noopener"><img src="'.$url.'" alt="Review" loading="lazy" style="max-height:96px;max-width:160px;border-radius:6px;object-fit:cover"></a>',
            in_array($r->kind, [CustomerReview::PHOTO, CustomerReview::VIDEO], true) => '<span style="color:#6b7280">File belum terunduh dari WhatsApp</span>',
            default => '',
        };

        return new HtmlString('<div style="display:grid;gap:.35rem">'.$media.$quote.'</div>');
    }
}
