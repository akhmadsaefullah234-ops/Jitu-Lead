<?php

namespace App\Filament\Resources\Affiliates;

use App\Enums\Role;
use App\Filament\Resources\Affiliates\Pages\ListAffiliates;
use App\Models\Affiliate;
use App\Models\AffiliateCommission;
use App\Models\AffiliateProgram;
use App\Models\Store;
use App\Store\Affiliates\Commissions;
use App\Support\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * Pengaturan & Alat > Afiliasi (Prompt AY): the members of the store's affiliate programme with their tier, clicks,
 * orders, packages delivered and commission; suspend / activate; the "siap bayar" list (ReadyPayouts) where the owner
 * marks a manual transfer paid; CSV export. Admins only: the payout account is shown only on the "siap bayar" list.
 */
class AffiliateResource extends Resource
{
    protected static ?string $model = Affiliate::class;

    protected static ?string $slug = 'afiliasi';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    protected static ?string $modelLabel = 'afiliasi';

    protected static ?string $pluralModelLabel = 'afiliasi';

    protected static ?string $navigationLabel = 'Afiliasi';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return app(CurrentTenant::class)->roleOf(auth()->user()) === Role::Admin && (bool) Store::current()?->enabled;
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
        $count = Affiliate::query()->where('status', Affiliate::PENDING)->count();

        return $count > 0 ? (string) $count : null;
    }

    /** @param  Builder<Affiliate>  $query */
    public static function withTotals(Builder $query): Builder
    {
        $sum = fn (string $status) => AffiliateCommission::query()->withoutGlobalScopes()->whereColumn('affiliate_commissions.affiliate_id', 'affiliates.id')
            ->where('affiliate_commissions.status', $status)->selectRaw('coalesce(sum(amount), 0)');

        return $query->select('affiliates.*')
            ->selectSub(fn ($q) => $q->from('affiliate_clicks')->whereColumn('affiliate_clicks.affiliate_id', 'affiliates.id')->selectRaw('count(*)'), 'clicks_count')
            ->selectSub(AffiliateCommission::query()->withoutGlobalScopes()->whereColumn('affiliate_commissions.affiliate_id', 'affiliates.id')->where('type', AffiliateCommission::ORDER)
                ->where(fn ($q) => $q->whereNull('void_reason')->orWhere('void_reason', 'not like', 'Rujuk diri sendiri%'))->selectRaw('count(*)'), 'orders_count')
            ->selectSub(AffiliateCommission::query()->withoutGlobalScopes()->whereColumn('affiliate_commissions.affiliate_id', 'affiliates.id')
                ->where('type', AffiliateCommission::ORDER)->where('status', '!=', AffiliateCommission::VOID)->whereNotNull('delivered_at')->selectRaw('coalesce(sum(packages), 0)'), 'delivered_count')
            ->selectSub(AffiliateCommission::query()->withoutGlobalScopes()->whereColumn('affiliate_commissions.affiliate_id', 'affiliates.id')
                ->where('type', AffiliateCommission::ORDER)->where('status', '!=', AffiliateCommission::VOID)->where('month', Commissions::month())->selectRaw('coalesce(sum(packages), 0)'), 'month_count')
            ->selectSub($sum(AffiliateCommission::PENDING), 'pending_sum')
            ->selectSub($sum(AffiliateCommission::APPROVED), 'approved_sum')
            ->selectSub($sum(AffiliateCommission::PAID), 'paid_sum');
    }

    public static function table(Table $table): Table
    {
        $rupiah = fn ($state) => 'Rp'.number_format((int) $state, 0, ',', '.');
        $settings = AffiliateProgram::current()->settings();

        return $table->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => static::withTotals($query))
            ->columns([
                TextColumn::make('nickname')->label('Nama panggilan')->searchable()->weight('bold')->description(fn (Affiliate $r) => $r->code),
                TextColumn::make('status')->label('Status')->badge()->formatStateUsing(fn ($state) => Affiliate::STATUSES[$state] ?? $state)
                    ->color(fn ($state) => match ($state) {
                        Affiliate::ACTIVE => 'success', Affiliate::PENDING => 'warning', default => 'gray'
                    })
                    ->tooltip(fn (Affiliate $r) => $r->status_note),
                TextColumn::make('month_count')->label('Tingkat bulan ini')->state(fn (Affiliate $r) => $settings->tier((int) $r->month_count)['name'].' · '.(int) $r->month_count.' paket'),
                TextColumn::make('clicks_count')->label('Klik')->numeric()->sortable(query: fn (Builder $q, string $d) => $q->orderBy('clicks_count', $d)),
                TextColumn::make('orders_count')->label('Pesanan')->numeric()->sortable(query: fn (Builder $q, string $d) => $q->orderBy('orders_count', $d)),
                TextColumn::make('delivered_count')->label('Diterima')->numeric()->sortable(query: fn (Builder $q, string $d) => $q->orderBy('delivered_count', $d)),
                TextColumn::make('pending_sum')->label('Menunggu')->formatStateUsing($rupiah),
                TextColumn::make('approved_sum')->label('Sah')->formatStateUsing($rupiah)->sortable(query: fn (Builder $q, string $d) => $q->orderBy('approved_sum', $d)),
                TextColumn::make('paid_sum')->label('Dibayar')->formatStateUsing($rupiah)->toggleable(),
                TextColumn::make('channel')->label('Kanal')->formatStateUsing(fn ($state) => Affiliate::CHANNELS[$state] ?? '-')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Gabung')->since()->sortable(),
            ])
            ->filters([SelectFilter::make('status')->label('Status')->options(Affiliate::STATUSES)])
            ->recordActions([
                Action::make('detail')->label('Rincian')->icon(Heroicon::OutlinedEye)->color('gray')->modalSubmitAction(false)->modalCancelActionLabel('Tutup')
                    ->modalHeading(fn (Affiliate $r) => $r->nickname.' ('.$r->code.')')
                    ->modalContent(fn (Affiliate $r) => new HtmlString(self::detail($r))),
                Action::make('approve')->label('Aktifkan')->icon(Heroicon::OutlinedCheck)->color('success')
                    ->visible(fn (Affiliate $r) => in_array($r->status, [Affiliate::PENDING, Affiliate::SUSPENDED], true))->requiresConfirmation()
                    ->action(function (Affiliate $r) {
                        $r->forceFill(['status' => Affiliate::ACTIVE, 'approved_at' => $r->approved_at ?? now(), 'suspended_at' => null, 'status_note' => 'Diaktifkan '.auth()->user()?->name])->save();
                        Notification::make()->title('Afiliasi aktif')->success()->send();
                    }),
                Action::make('suspend')->label('Tangguhkan')->icon(Heroicon::OutlinedNoSymbol)->color('danger')
                    ->visible(fn (Affiliate $r) => in_array($r->status, [Affiliate::ACTIVE, Affiliate::PENDING], true))
                    ->schema([
                        Textarea::make('why')->label('Alasan')->required()->maxLength(250),
                        Toggle::make('void')->label('Gugurkan komisi yang masih menunggu')->helperText('Untuk pelanggaran (rujuk diri sendiri, iklan merek). Komisi yang sudah sah tidak diubah.'),
                    ])
                    ->action(function (Affiliate $r, array $data) {
                        $r->forceFill(['status' => Affiliate::SUSPENDED, 'suspended_at' => now(), 'status_note' => mb_substr('Ditangguhkan: '.$data['why'], 0, 300)])->save();

                        if ($data['void'] ?? false) {
                            $r->commissions()->where('status', AffiliateCommission::PENDING)->update(['status' => AffiliateCommission::VOID, 'void_reason' => mb_substr('Pelanggaran: '.$data['why'], 0, 200)]);
                        }

                        Notification::make()->title('Afiliasi ditangguhkan')->success()->send();
                    }),
                Action::make('sample')->label('Paket contoh dikirim')->icon(Heroicon::OutlinedGift)->color('gray')
                    ->visible(fn (Affiliate $r) => $r->sample_sent_at === null && $settings->sampleAfter() > 0
                        && $r->commissions()->where('type', AffiliateCommission::ORDER)->whereIn('status', [AffiliateCommission::APPROVED, AffiliateCommission::PAID])->count() >= $settings->sampleAfter())
                    ->requiresConfirmation()
                    ->action(fn (Affiliate $r) => $r->forceFill(['sample_sent_at' => now()])->save()),
            ]);
    }

    /** The affiliate's lines (newest 30) for the "Rincian" modal: order number, never the buyer. */
    private static function detail(Affiliate $affiliate): string
    {
        $rows = $affiliate->commissions()->with('order:id,number')->latest('id')->limit(30)->get()->map(fn (AffiliateCommission $c) => '<tr>'
            .'<td style="padding:4px 8px">'.e($c->created_at?->timezone(config('app.timezone'))->format('d-m-Y')).'</td>'
            .'<td style="padding:4px 8px">'.e(AffiliateCommission::TYPES[$c->type] ?? $c->type).($c->order ? ' '.e($c->order->number) : '').($c->month ? ' · '.e($c->month) : '').'</td>'
            .'<td style="padding:4px 8px">'.e(AffiliateCommission::STATUSES[$c->status] ?? $c->status).($c->void_reason ? ' ('.e($c->void_reason).')' : '').'</td>'
            .'<td style="padding:4px 8px;text-align:right">'.($c->packages ? $c->packages.' paket · ' : '').'Rp'.number_format($c->amount, 0, ',', '.').'</td></tr>')->implode('');

        return '<p style="margin-bottom:.5rem">Rekening: '.e($affiliate->maskedPayout()).' (lengkap di Siap bayar). Kanal: '.e(Affiliate::CHANNELS[$affiliate->channel] ?? '-').'. '
            .'Gabung '.e($affiliate->created_at?->timezone(config('app.timezone'))->format('d-m-Y')).'.'.($affiliate->status_note ? ' Catatan: '.e($affiliate->status_note) : '').'</p>'
            .($rows === '' ? '<p>Belum ada komisi.</p>' : '<table style="width:100%;font-size:.875rem;border-collapse:collapse">'.$rows.'</table>');
    }

    public static function getPages(): array
    {
        return ['index' => ListAffiliates::route('/')];
    }
}
