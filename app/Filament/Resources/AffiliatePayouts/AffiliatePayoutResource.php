<?php

namespace App\Filament\Resources\AffiliatePayouts;

use App\Filament\Resources\AffiliatePayouts\Pages\ReadyPayouts;
use App\Filament\Resources\Affiliates\AffiliateResource;
use App\Models\Affiliate;
use App\Models\AffiliateCommission;
use App\Models\AffiliateProgram;
use App\Store\Affiliates\Payouts;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Afiliasi > Siap bayar (Prompt AY): affiliates whose approved commission reached the minimum payout, with the payout
 * account (the only place it is shown). The owner transfers by hand, then "Tandai dibayar" with the date and a note.
 * Admins only, like the affiliate list.
 */
class AffiliatePayoutResource extends Resource
{
    protected static ?string $model = Affiliate::class;

    protected static ?string $slug = 'afiliasi-siap-bayar';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $modelLabel = 'afiliasi siap bayar';

    protected static ?string $pluralModelLabel = 'siap bayar';

    protected static ?string $navigationLabel = 'Siap bayar';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return AffiliateResource::canAccess();
    }

    public static function canViewAny(): bool
    {
        return static::canAccess();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        $settings = AffiliateProgram::current()->settings();
        $min = max(1, $settings->minPayout());
        $sum = fn () => DB::table('affiliate_commissions')->whereColumn('affiliate_commissions.affiliate_id', 'affiliates.id')
            ->where('affiliate_commissions.status', AffiliateCommission::APPROVED)->selectRaw('coalesce(sum(amount), 0)');

        return $table->defaultSort('ready_sum', 'desc')
            ->filters([])
            // Only the approved amount, at or over the minimum.
            ->modifyQueryUsing(fn (Builder $query) => $query->select('affiliates.*')->selectSub($sum(), 'ready_sum')
                ->whereIn('affiliates.id', DB::table('affiliate_commissions')->select('affiliate_id')->where('status', AffiliateCommission::APPROVED)
                    ->groupBy('affiliate_id')->havingRaw('sum(amount) >= ?', [$min])))
            ->columns([
                TextColumn::make('nickname')->label('Afiliasi')->weight('bold')->description(fn (Affiliate $r) => $r->code),
                TextColumn::make('payout')->label('Rekening')->state(fn (Affiliate $r) => $r->payoutLine())->copyable()->wrap(),
                TextColumn::make('ready_sum')->label('Siap bayar')->formatStateUsing(fn ($state) => 'Rp'.number_format((int) $state, 0, ',', '.'))->weight('bold'),
                TextColumn::make('status')->label('Status')->formatStateUsing(fn ($state) => Affiliate::STATUSES[$state] ?? $state)->badge()->color('gray'),
            ])
            ->recordActions([
                Action::make('paid')->label('Tandai dibayar')->icon(Heroicon::OutlinedCheckCircle)->color('success')
                    ->modalDescription(fn (Affiliate $r) => 'Pastikan Anda sudah mentransfer Rp'.number_format((int) $r->ready_sum, 0, ',', '.').' ke '.$r->payoutLine().'.')
                    ->schema([
                        DatePicker::make('paid_on')->label('Tanggal transfer')->default(now())->required()->maxDate(now()),
                        TextInput::make('note')->label('Catatan')->maxLength(300)->placeholder('No. referensi transfer'),
                    ])
                    ->action(function (Affiliate $r, array $data) {
                        $payout = Payouts::markPaid($r, Carbon::parse($data['paid_on']), $data['note'] ?? null, auth()->user());
                        Notification::make()->title($payout ? 'Ditandai dibayar Rp'.number_format($payout->amount, 0, ',', '.') : 'Tidak ada komisi sah untuk dibayar')
                            ->{$payout ? 'success' : 'warning'}()->send();
                    }),
            ])
            ->emptyStateHeading('Belum ada yang siap dibayar');
    }

    public static function getPages(): array
    {
        return ['index' => ReadyPayouts::route('/')];
    }
}
