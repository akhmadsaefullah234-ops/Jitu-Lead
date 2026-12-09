<?php

namespace App\Filament\Resources\StoreCustomers;

use App\Enums\Role;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\StoreCustomers\Pages\ListStoreCustomers;
use App\Models\Store;
use App\Models\StoreCustomer;
use App\Models\StoreOrder;
use App\Support\CurrentTenant;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pengaturan & Alat > Pelanggan toko (Prompt AX): the buyers who chose to keep an account at the online store, with
 * how many store orders they made with their number and how much they spent (cancelled orders not counted). Read
 * only: an account is the buyer's own (they change or delete it in "Akun saya"); their orders are worked on the lead.
 * CSV export for the agency's admins only.
 */
class StoreCustomerResource extends Resource
{
    protected static ?string $model = StoreCustomer::class;

    protected static ?string $slug = 'pelanggan-toko';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $modelLabel = 'pelanggan toko';

    protected static ?string $pluralModelLabel = 'pelanggan toko';

    protected static ?string $navigationLabel = 'Pelanggan toko';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return in_array(app(CurrentTenant::class)->roleOf(auth()->user()), [Role::Admin, Role::Manager], true) && (bool) Store::current()?->enabled;
    }

    public static function canExport(): bool
    {
        return app(CurrentTenant::class)->roleOf(auth()->user()) === Role::Admin && static::canAccess();
    }

    public static function canViewAny(): bool
    {
        return static::canAccess();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /** @param  Builder<StoreCustomer>  $query */
    public static function withTotals(Builder $query): Builder
    {
        $orders = fn () => StoreOrder::query()->withoutGlobalScopes()->whereColumn('store_orders.tenant_id', 'store_customers.tenant_id')
            ->whereColumn('store_orders.phone_hash', 'store_customers.phone_hash')->where('store_orders.status', '!=', StoreOrder::CANCELLED);

        return $query->select('store_customers.*')
            ->selectSub($orders()->selectRaw('count(*)'), 'orders_count')
            ->selectSub($orders()->selectRaw('coalesce(sum(store_orders.total), 0)'), 'orders_total')
            ->selectSub($orders()->selectRaw('max(store_orders.created_at)'), 'last_order_at');
    }

    public static function table(Table $table): Table
    {
        $rupiah = fn ($state) => 'Rp'.number_format((int) $state, 0, ',', '.');
        $bought = fn (Builder $q) => $q->whereExists(fn ($s) => $s->from('store_orders')->whereColumn('store_orders.tenant_id', 'store_customers.tenant_id')
            ->whereColumn('store_orders.phone_hash', 'store_customers.phone_hash')->where('store_orders.status', '!=', StoreOrder::CANCELLED));

        return $table->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => static::withTotals($query)->with(['lead', 'primaryAddress']))
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable()->weight('bold')->placeholder('Belum diisi')
                    ->url(fn (StoreCustomer $r) => $r->lead ? LeadResource::getUrl('edit', ['record' => $r->lead]) : null),
                TextColumn::make('phone')->label('WhatsApp')->searchable()->copyable(),
                TextColumn::make('email')->label('Email')->searchable()->placeholder('-')->toggleable(),
                IconColumn::make('promo_opt_in')->label('Setuju promo')->boolean()
                    ->tooltip(fn (StoreCustomer $r) => $r->promo_opt_in_at ? 'Disetujui '.$r->promo_opt_in_at->timezone(config('app.timezone'))->format('d-m-Y H:i') : null),
                TextColumn::make('orders_count')->label('Pesanan')->numeric()->sortable(query: fn (Builder $q, string $direction) => $q->orderBy('orders_count', $direction)),
                TextColumn::make('orders_total')->label('Total belanja')->formatStateUsing($rupiah)->sortable(query: fn (Builder $q, string $direction) => $q->orderBy('orders_total', $direction)),
                TextColumn::make('primaryAddress.summary')->label('Alamat utama')->limit(50)->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('last_order_at')->label('Pesanan terakhir')->since()->placeholder('-')->sortable(query: fn (Builder $q, string $direction) => $q->orderBy('last_order_at', $direction)),
                TextColumn::make('created_at')->label('Daftar')->since()->sortable(),
            ])
            ->filters([
                TernaryFilter::make('bought')->label('Pernah beli')->placeholder('Semua')->trueLabel('Pernah beli')->falseLabel('Belum pernah beli')
                    ->queries(true: $bought, false: fn (Builder $q) => $q->whereNot(fn (Builder $w) => $bought($w)), blank: fn (Builder $q) => $q),
                TernaryFilter::make('promo_opt_in')->label('Setuju promo')->placeholder('Semua')->trueLabel('Setuju promo')->falseLabel('Tidak setuju'),
                Filter::make('no_address')->label('Belum punya alamat')->query(fn (Builder $q) => $q->whereDoesntHave('addresses')),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListStoreCustomers::route('/')];
    }
}
