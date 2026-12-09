<?php

namespace App\Filament\Resources\StoreOrders;

use App\Ai\ClosedOrder;
use App\Enums\Role;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\StoreOrders\Pages\ListStoreOrders;
use App\Models\Store;
use App\Models\StoreOrder;
use App\Store\CodConfirmation;
use App\Store\PlaceOrder;
use App\Support\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/**
 * Pengaturan & Alat > Pesanan toko (Prompt AA): every checkout of the online store, with what it became in the CRM.
 * The order itself is worked on its lead like any other order; here CS confirms a COD order the buyer did not answer
 * on WhatsApp, marks an order that needed a check (the lead already had one open) as checked, or cancels an order that
 * is not in the CRM flow yet, which gives its stock back. A recorded order is cancelled on its lead (tahap Dibatalkan).
 */
class StoreOrderResource extends Resource
{
    protected static ?string $model = StoreOrder::class;

    protected static ?string $slug = 'pesanan-toko';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static ?string $modelLabel = 'pesanan toko';

    protected static ?string $pluralModelLabel = 'pesanan toko';

    protected static ?string $navigationLabel = 'Pesanan toko';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return in_array(app(CurrentTenant::class)->roleOf(auth()->user()), [Role::Admin, Role::Manager], true) && (bool) Store::current()?->enabled;
    }

    public static function canViewAny(): bool
    {
        return static::canAccess();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = StoreOrder::query()->whereIn('status', [StoreOrder::COD_CHECK, StoreOrder::REVIEW])->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        $rupiah = fn ($state) => 'Rp'.number_format((int) $state, 0, ',', '.');

        return $table->defaultSort('id', 'desc')->modifyQueryUsing(fn ($query) => $query->with(['lead', 'affiliate', 'commission.affiliate']))->columns([
            TextColumn::make('number')->label('No. pesanan')->searchable()->copyable()->weight('bold'),
            TextColumn::make('lead.name')->label('Pembeli')->searchable()
                ->url(fn (StoreOrder $r) => $r->lead ? LeadResource::getUrl('edit', ['record' => $r->lead]) : null),
            TextColumn::make('items')->label('Barang')->wrap()
                ->formatStateUsing(fn ($state, StoreOrder $r) => collect((array) $r->items)->map(fn ($i) => ($i['quantity'] ?? 1).'× '.trim(($i['name'] ?? '').' '.($i['variant'] ?? '')))->implode(', ')),
            TextColumn::make('total')->label('Total')->formatStateUsing($rupiah)->sortable(),
            // Prompt AY: the affiliate whose link brought the order (a refused self-referral shows as such).
            TextColumn::make('affiliate_ref')->label('Afiliasi perujuk')->placeholder('-')->wrap()
                ->state(fn (StoreOrder $r) => $r->affiliate ? $r->affiliate->nickname.' ('.$r->affiliate->code.')'.($r->affiliate_discount > 0 ? ' · potongan '.$rupiah($r->affiliate_discount) : '')
                    : ($r->commission?->affiliate ? 'Ditolak: '.$r->commission->void_reason.' ('.$r->commission->affiliate->code.')' : null)),
            TextColumn::make('payment_type')->label('Bayar')->badge()->formatStateUsing(fn ($state) => $state === 'cod' ? 'COD' : 'Transfer')->color('gray'),
            TextColumn::make('status')->label('Status')->badge()->formatStateUsing(fn ($state) => StoreOrder::STATUSES[$state] ?? $state)
                ->color(fn ($state) => match ($state) {
                    StoreOrder::RECORDED => 'success', StoreOrder::CANCELLED => 'gray', default => 'warning'
                }),
            TextColumn::make('note')->label('Catatan')->limit(60)->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('created_at')->label('Masuk')->since()->sortable(),
        ])->filters([
            SelectFilter::make('status')->label('Status')->options(StoreOrder::STATUSES),
            SelectFilter::make('payment_type')->label('Bayar')->options(['cod' => 'COD', 'transfer' => 'Transfer']),
        ])->recordActions([
            Action::make('confirmCod')->label('Konfirmasi COD')->icon(Heroicon::OutlinedCheck)->color('success')
                ->visible(fn (StoreOrder $r) => $r->status === StoreOrder::COD_CHECK)
                ->requiresConfirmation()->modalDescription('Pakai ini bila pembeli sudah setuju lewat telepon atau chat lain. Pesanan masuk alur order biasa.')
                ->action(function (StoreOrder $r) {
                    $result = app(CodConfirmation::class)->confirm($r, auth()->user(), 'oleh '.auth()->user()?->name);
                    $ok = in_array($result['status'], ['tercatat', ClosedOrder::SAME], true) || $r->fresh()->status === StoreOrder::RECORDED;
                    Notification::make()->title($ok ? 'COD dikonfirmasi' : 'Belum bisa dikonfirmasi')->body($ok ? null : $result['pesan'])->{$ok ? 'success' : 'danger'}()->send();
                }),
            Action::make('checked')->label('Sudah dicek')->icon(Heroicon::OutlinedCheckBadge)->color('gray')
                ->visible(fn (StoreOrder $r) => $r->status === StoreOrder::REVIEW)
                ->modalDescription(new HtmlString('Lead ini sudah punya pesanan terbuka, jadi pesanan toko tidak menimpanya. Ubah order di halaman lead bila perlu, lalu tandai sudah dicek. Stoknya tetap dipegang sampai lead dibatalkan.'))
                ->action(function (StoreOrder $r) {
                    $r->forceFill(['status' => StoreOrder::RECORDED, 'note' => trim(($r->note ? $r->note.' · ' : '').'Dicek '.auth()->user()?->name)])->save();
                    Notification::make()->title('Ditandai sudah dicek')->success()->send();
                }),
            Action::make('cancel')->label('Batalkan')->icon(Heroicon::OutlinedXMark)->color('danger')
                ->visible(fn (StoreOrder $r) => in_array($r->status, [StoreOrder::COD_CHECK, StoreOrder::REVIEW], true))
                ->schema([Textarea::make('why')->label('Alasan')->required()->maxLength(200)])
                ->modalDescription('Stok pesanan ini dikembalikan.')
                ->action(function (StoreOrder $r, array $data) {
                    app(PlaceOrder::class)->undo($r, (string) $data['why'], auth()->user());
                    Notification::make()->title('Pesanan dibatalkan, stok dikembalikan')->success()->send();
                }),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListStoreOrders::route('/')];
    }
}
