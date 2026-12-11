<?php

namespace App\Filament\Resources\Shipments;

use App\Automation\StageAutomation;
use App\Filament\Pages\Inbox;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Shipments\Pages\ListShipments;
use App\Filament\Support\LocationActions;
use App\Filament\Support\MobileDetails;
use App\Filament\Support\ShipmentActions;
use App\Models\CarrierAccount;
use App\Models\Property;
use App\Models\Shipment;
use App\Models\StockReservation;
use App\Shipping\Carriers\ShipmentStatus;
use App\Shipping\Shipments\DeliveryFailures;
use App\Shipping\Shipments\LabelSheet;
use App\Shipping\Shipments\LabelStore;
use App\Shipping\Shipments\LinkPayment;
use App\Shipping\Shipments\ProviderLocations;
use App\Shipping\Shipments\Shipments;
use App\Shipping\Shipments\ShippingTasks;
use App\Store\Stock;
use App\Support\CurrentTenant;
use App\Support\LeadSearch;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\View;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * "Pengiriman" (main menu, shops with a shipping provider): every parcel, by what it needs next. Unprinted first,
 * then printed and waiting for the courier, on the way, needing action, delivered and cancelled. Labels are
 * printed from here in one PDF (optionally after a packing list); each run is kept to download again. Admins
 * and team leaders see every parcel; an agent only those of their own leads.
 */
class ShipmentResource extends Resource
{
    protected static ?string $model = Shipment::class;

    protected static ?string $slug = 'kiriman';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?string $modelLabel = 'kiriman';

    protected static ?string $pluralModelLabel = 'kiriman';

    protected static ?string $navigationLabel = 'Pengiriman';

    protected static ?int $navigationSort = 4;

    /** Sidebar group (App\Providers\Filament\AppPanelProvider::navigationGroups). */
    protected static string|\UnitEnum|null $navigationGroup = 'Penjualan';

    public static function canAccess(): bool
    {
        return ShipmentActions::available();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereIn('lead_id', LeadResource::getEloquentQuery()->select('leads.id'));
    }

    /**
     * Red: parcels with a problem nobody has handled yet (failed pickups, failed deliveries without a CS note);
     * otherwise amber: labels not printed yet.
     */
    public static function getNavigationBadge(): ?string
    {
        $problems = ShippingTasks::problems();

        if ($problems > 0) {
            return (string) $problems;
        }

        $unprinted = static::getEloquentQuery()->tab('unprinted')->count();

        return $unprinted > 0 ? (string) $unprinted : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return ShippingTasks::problems() > 0 ? 'Gagal dijemput, dan gagal antar yang belum dihubungi CS' : 'Label belum dicetak';
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return ShippingTasks::problems() > 0 ? 'danger' : 'warning';
    }

    /**
     * "Saldo Everpro rendah" (below Pengaturan > Pengiriman > Peringatan saldo, Rp100.000 by default) and how many
     * parcels wait for balance; null when neither. Shown in the Pengiriman menu and the settings.
     */
    public static function balanceWarning(): ?HtmlString
    {
        $account = CarrierAccount::query()->first();

        if ($account === null || ! $account->hasCredentials()) {
            return null;
        }

        $rp = fn (int $v) => 'Rp'.number_format($v, 0, ',', '.');
        $waiting = Shipment::query()->tab('balance')->count();
        $low = Shipments::lowBalance($account);

        if (! $low && $waiting === 0) {
            return null;
        }

        $label = config('carriers.labels.'.$account->provider, 'penyedia');
        $tz = app(CurrentTenant::class)->get()?->timezone ?: 'Asia/Jakarta';
        $parts = array_filter([
            $low ? 'Saldo '.$label.' rendah: <strong>'.e($rp((int) $account->balance)).'</strong> (dicek '.e($account->balance_at?->timezone($tz)->format('d M H:i') ?? '-').', batas peringatan '.e($rp(Shipments::lowBalanceLevel($account))).').' : null,
            $waiting > 0 ? '<strong>'.$waiting.' kiriman menunggu saldo</strong>; dicoba lagi otomatis setelah saldo cukup (dicek tiap 10 menit).' : null,
        ]);

        return new HtmlString('<span style="display:inline-block;padding:.4rem .7rem;border-radius:.5rem;background:#fef3c7;color:#92400e;font-size:.875rem">⚠ '
            .implode(' ', $parts).' Isi saldo di dashboard '.e($label).'.</span>');
    }

    /** Red: parcels on their way whose status has not been refreshed for 6 hours (tracking failed or missed). */
    public static function trackingWarning(): ?HtmlString
    {
        $stale = static::getEloquentQuery()->trackingStale();
        $count = (clone $stale)->count();

        if ($count === 0) {
            return null;
        }

        $tz = app(CurrentTenant::class)->get()?->timezone ?: 'Asia/Jakarta';
        $oldest = (clone $stale)->get(['tracked_at', 'awb_notified_at', 'updated_at'])->map(fn (Shipment $s) => $s->lastUpdatedAt())->filter()->min();

        return new HtmlString('<span style="display:inline-block;padding:.4rem .7rem;border-radius:.5rem;background:#fee2e2;color:#991b1b;font-size:.875rem">⚠ <strong>'
            .$count.' kiriman belum diperbarui lebih dari '.Shipment::STALE_TRACKING_HOURS.' jam</strong>'
            .($oldest ? ' (terlama: '.e($oldest->timezone($tz)->format('d M H:i')).')' : '').'. Pelacakan otomatis mungkin gagal; statusnya bisa sudah berubah di '
            .e(config('carriers.labels.'.(CarrierAccount::query()->value('provider') ?? 'everpro'), 'penyedia')).'.</span>');
    }

    /** Ongkir, biaya COD, dana cair and cashback as the provider reports them (only what is known). */
    public static function fees(Shipment $r): array
    {
        $rp = fn (?int $v) => 'Rp'.number_format((int) $v, 0, ',', '.');

        return array_values(array_filter([
            $r->price !== null ? 'Ongkir '.$rp($r->price) : null,
            $r->cod_fee !== null && $r->is_cod ? 'Biaya COD '.$rp($r->cod_fee) : null,
            $r->cod_disbursement !== null && $r->is_cod ? 'Cair '.$rp($r->cod_disbursement) : null,
            $r->cashback ? 'Cashback '.$rp($r->cashback) : null,
        ]));
    }

    public static function table(Table $table): Table
    {
        $rp = fn (?int $v) => 'Rp'.number_format((int) $v, 0, ',', '.');
        $tz = fn () => app(CurrentTenant::class)->get()?->timezone ?: 'Asia/Jakarta';

        return $table
            // A buyer's "0812 3456 7890" is one phone number, not three words.
            ->splitSearchTerms(false)
            ->searchPlaceholder('Cari resi, nomor order, nomor HP, nama pembeli')
            ->modifyQueryUsing(fn (Builder $query, $livewire) => $query->with(['lead:id,name,phone,variant,quantity,order_items,property_id,owner_id,shipping_address,shipping_address_parts,deal_value,shipping_cost,provider_location_state', 'lead.property:id,name', 'lead.owner:id,name', 'printer:id,name'])
                ->when(self::onDeliveryFailedTab($livewire ?? null), fn (Builder $q) => $q->with('parcelFollowUp')))
            ->columns([
                // Prompt BB: each row in blocks (Order, Status, Penerima, Paket, Kurir, Aksi); on phones every row is a card.
                // One search box: resi, order number (ours or the provider's), the buyer's phone or name.
                TextColumn::make('order')->label('Order')->weight('bold')
                    ->state(fn (Shipment $r) => $r->provider_order_no ?: ($r->client_order_no ?: '#'.$r->getKey()))
                    ->searchable(query: fn (Builder $query, string $search) => self::search($query, $search))
                    ->sortable(['created_at'])
                    ->description(fn (Shipment $r) => self::orderBlock($r, $tz()), 'below'),
                TextColumn::make('status')->label('Status')->badge()
                    ->state(fn (Shipment $r) => self::status($r))
                    ->tooltip(fn (Shipment $r) => $r->pickedUp() ? ShipmentActions::PICKED_UP_HINT.' untuk membatalkan.' : null)
                    ->color(fn (Shipment $r) => match (true) {
                        $r->waitingBalance() => 'warning',
                        $r->state === Shipment::FAILED, in_array($r->status, ShipmentStatus::ACTION, true) => 'danger',
                        $r->status === ShipmentStatus::DELIVERED => 'success',
                        $r->state === Shipment::CANCELLED => 'gray',
                        default => 'info',
                    })
                    ->description(fn (Shipment $r) => self::statusBlock($r, $tz())),
                TextColumn::make('lead.name')->label('Penerima')->weight('bold')->wrap()
                    ->url(fn (Shipment $r) => $r->lead ? Inbox::getUrl(['lead' => $r->lead_id]) : null)
                    ->description(fn (Shipment $r) => self::recipientBlock($r)),
                // Only on "Gagal dijemput": since when (and how many days), and the courier's reason.
                TextColumn::make('pickup_failed_at')->label('Gagal dijemput sejak')->placeholder('-')
                    ->visible(fn ($livewire) => self::onPickupFailedTab($livewire))
                    ->state(fn (Shipment $r) => $r->pickup_failed_at?->timezone($tz())->format('d M Y H:i'))
                    ->description(fn (Shipment $r) => $r->pickup_failed_at ? self::daysAgo($r->pickup_failed_at, $tz()) : null)
                    ->color('danger')->weight('bold'),
                TextColumn::make('pickup_reason')->label('Alasan kurir')->placeholder('-')->wrap()
                    ->visible(fn ($livewire) => self::onPickupFailedTab($livewire))
                    ->state(fn (Shipment $r) => $r->pickupFailedReason()),
                // Only on "Gagal dikirim" (Prompt V): the phone that opens the chat, since when and how often the courier
                // failed, its last reason, the automatic follow-up, and what CS last noted.
                TextColumn::make('lead.phone')->label('No. HP')->placeholder('-')
                    ->visible(fn ($livewire) => self::onDeliveryFailedTab($livewire))
                    ->url(fn (Shipment $r) => $r->lead ? Inbox::getUrl(['lead' => $r->lead_id]) : null)
                    ->description('Buka chat')->icon(Heroicon::OutlinedChatBubbleLeftRight),
                TextColumn::make('delivery_failed_at')->label('Gagal antar sejak')->placeholder('-')
                    ->visible(fn ($livewire) => self::onDeliveryFailedTab($livewire))
                    ->state(fn (Shipment $r) => $r->delivery_failed_at?->timezone($tz())->translatedFormat('d M Y H:i'))
                    ->description(fn (Shipment $r) => $r->delivery_failed_at ? self::daysAgo($r->delivery_failed_at, $tz()) : null)
                    ->color('danger')->weight('bold'),
                TextColumn::make('delivery_attempts')->label('Percobaan antar')
                    ->visible(fn ($livewire) => self::onDeliveryFailedTab($livewire))
                    ->state(fn (Shipment $r) => $r->deliveryAttempts().'x')
                    ->description(fn (Shipment $r) => $r->status === ShipmentStatus::RETURNING ? 'sedang dikembalikan' : null),
                TextColumn::make('delivery_reason')->label('Alasan kurir terakhir')->placeholder('-')->wrap()
                    ->visible(fn ($livewire) => self::onDeliveryFailedTab($livewire))
                    ->state(fn (Shipment $r) => $r->deliveryFailedReason()),
                TextColumn::make('follow_up')->label('Follow up otomatis')->wrap()
                    ->visible(fn ($livewire) => self::onDeliveryFailedTab($livewire))
                    ->state(fn (Shipment $r) => DeliveryFailures::followUpStatus($r)),
                TextColumn::make('cs_note')->label('Catatan CS terakhir')->placeholder('Belum ada')->wrap()
                    ->visible(fn ($livewire) => self::onDeliveryFailedTab($livewire))
                    ->state(fn (Shipment $r) => DeliveryFailures::lastNote($r))
                    ->description(fn (Shipment $r) => $r->cs_noted_at?->timezone($tz())->translatedFormat('d M H:i')),
                TextColumn::make('items')->label('Paket')->state(fn (Shipment $r) => self::items($r))->wrap()
                    ->description(fn (Shipment $r) => self::parcelBlock($r)),
                TextColumn::make('awb')->label('Kurir')->copyable()->copyMessage('Nomor resi disalin')->placeholder('Belum ada resi')
                    ->extraAttributes(['class' => 'jl-awb'])
                    ->description(fn (Shipment $r) => $r->courier ?: '-', 'above')
                    ->description(fn (Shipment $r) => self::courierBlock($r, $tz())),
                MobileDetails::secondary(TextColumn::make('printed_at'))->label('Dicetak')->dateTime('d M H:i')->timezone($tz())->placeholder('Belum')->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->description(fn (Shipment $r) => $r->printed_at ? trim(($r->printer?->name ?? '').($r->print_count > 1 ? ' · '.$r->print_count.'x' : '')) ?: null : null),
                MobileDetails::toggle(),
            ])
            ->filters([
                // The dates are the period picker above the cards (ListShipments), for the cards and the table alike.
                SelectFilter::make('courier')->label('Kurir')
                    ->options(fn () => Shipment::query()->whereNotNull('courier')->distinct()->orderBy('courier')->pluck('courier', 'courier')->all()),
                SelectFilter::make('status')->label('Status kurir')->options(ShipmentStatus::LABELS)->multiple(),
                TernaryFilter::make('printed')->label('Label')->trueLabel('Sudah dicetak')->falseLabel('Belum dicetak')
                    ->queries(true: fn (Builder $q) => $q->whereNotNull('printed_at'), false: fn (Builder $q) => $q->whereNull('printed_at')),
                TernaryFilter::make('is_cod')->label('Cara bayar')->trueLabel('COD')->falseLabel('Transfer'),
                SelectFilter::make('produk')->label('Produk')
                    ->options(fn () => Property::query()->orderBy('name')->pluck('name', 'id')->all())->searchable()
                    ->query(fn (Builder $q, array $data) => filled($data['value'] ?? null) ? $q->whereHas('lead', fn ($l) => $l->where('property_id', (int) $data['value'])) : $q),
            ])
            ->recordActions([
                Action::make('openChat')->label('Buka chat')->icon(Heroicon::OutlinedChatBubbleLeftRight)->color('gray')
                    ->visible(fn (Shipment $r, $livewire) => self::onDeliveryFailedTab($livewire) && $r->lead !== null)
                    ->url(fn (Shipment $r) => Inbox::getUrl(['lead' => $r->lead_id])),
                Action::make('recordFollowUp')->label('Catat tindak lanjut')->icon(Heroicon::OutlinedPencilSquare)->color('warning')
                    ->visible(fn (Shipment $r) => DeliveryFailures::notable($r))
                    ->modalHeading(fn (Shipment $r) => 'Tindak lanjut paket '.($r->awb ?: '#'.$r->getKey()))
                    ->modalDescription('Hanya dicatat di JITU LEAD; tidak ada pesan yang dikirim ke pembeli dan tidak ada permintaan ke kurir.')->modalSubmitActionLabel('Simpan catatan')
                    ->fillForm(fn (Shipment $r) => ['outcome' => $r->cs_outcome, 'cause' => $r->return_cause, 'note' => $r->cs_note])
                    ->schema([
                        Select::make('outcome')->label('Tindak lanjut')->options(Shipment::CS_OUTCOMES)->required(),
                        Select::make('cause')->label('Penyebab gagal/retur')->options(Shipment::RETURN_CAUSES)
                            ->helperText('Kosongkan untuk mengikuti tindak lanjut (alamat diperbarui = Alamat; menolak atau tidak bisa dihubungi = Kesalahan pembeli). Kesalahan kurir tidak menaikkan risiko pembeli.'),
                        Textarea::make('note')->label('Catatan')->rows(3)->maxLength(1000),
                    ])
                    ->action(function (Shipment $record, array $data) {
                        DeliveryFailures::record($record, $data, auth()->user());
                        Notification::make()->title('Tindak lanjut dicatat')->success()->send();
                    }),
                Action::make('print')->label(fn (Shipment $r) => $r->printed_at ? 'Cetak ulang' : 'Cetak label')->icon(Heroicon::OutlinedPrinter)->color('gray')
                    ->visible(fn (Shipment $r) => $r->printable())
                    ->action(fn (Shipment $record, $livewire) => self::printNow(collect([$record]), $livewire, false)),
                ActionGroup::make([
                    Action::make('copyCourier')->label('Salin data untuk kurir')->icon(Heroicon::OutlinedClipboardDocumentList)->color('gray')
                        ->visible(fn (Shipment $r) => DeliveryFailures::inTab($r))
                        ->modalHeading('Data paket untuk kurir')->modalSubmitAction(false)->modalCancelActionLabel('Tutup')
                        ->modalDescription('Resi, penerima, nomor HP, alamat, alasan kurir dan tindak lanjut, siap ditempel ke kurir atau penyedia.')
                        ->schema(fn (Shipment $record) => [self::courierView(collect([$record]))]),
                    LocationActions::choose(fn ($record) => $record?->lead)->label('Pilih lokasi')
                        ->visible(fn (Shipment $record) => ShipmentActions::available() && in_array($record->state, [Shipment::FAILED, Shipment::PENDING], true)
                            && in_array($record->lead?->provider_location_state, [ProviderLocations::MULTIPLE, ProviderLocations::NONE], true)),
                    Action::make('retry')->label('Coba lagi')->icon(Heroicon::OutlinedArrowPath)->color('warning')
                        ->visible(fn (Shipment $r) => $r->retryable())
                        ->requiresConfirmation()->modalHeading(fn (Shipment $r) => $r->waitingBalance() ? 'Coba lagi setelah isi saldo?' : 'Coba lagi kiriman yang gagal?')
                        ->modalDescription(fn (Shipment $r) => ShipmentActions::retryDescription($r))->modalSubmitActionLabel('Coba lagi')
                        ->schema(fn (Shipment $r) => data_get($r->request, 'order_candidates') ? [
                            Select::make('order')->label('Order Everpro yang benar')->options((array) data_get($r->request, 'order_candidates'))->required()
                                ->helperText('Beberapa order cocok sama baiknya; pilih yang untuk kiriman ini.'),
                        ] : [])
                        ->action(fn (Shipment $record, array $data) => ShipmentActions::retryShipment($record, $data['order'] ?? null)),
                    Action::make('retryLabel')->label('Ambil ulang label')->icon(Heroicon::OutlinedArrowPath)->color('warning')
                        ->visible(fn (Shipment $r) => $r->printable() && $r->label_path === null && $r->label_failed_at !== null)
                        ->action(fn (Shipment $record) => app(LabelStore::class)->save($record)
                            ? Notification::make()->title('Label tersimpan')->body('Kiriman pindah ke "Belum dicetak".')->success()->send()
                            : Notification::make()->title('Label masih belum tersedia')->body('Coba lagi beberapa saat lagi, atau cetak dari dashboard penyedia.')->warning()->send()),
                    Action::make('markPrinted')->label('Tandai sudah dicetak')->icon(Heroicon::OutlinedCheck)->color('gray')
                        ->visible(fn (Shipment $r) => $r->printable() && $r->printed_at === null)
                        ->action(fn (Shipment $record) => self::mark(collect([$record]), true)),
                    Action::make('markUnprinted')->label('Tandai belum dicetak')->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
                        ->visible(fn (Shipment $r) => $r->printable() && $r->printed_at !== null)
                        ->action(fn (Shipment $record) => self::mark(collect([$record]), false)),
                    // Toko online stock (Prompt AA): a returned parcel's goods count again only once CS has them back.
                    Action::make('returnReceived')->label('Barang retur diterima')->icon(Heroicon::OutlinedArchiveBoxArrowDown)->color('gray')
                        ->visible(fn (Shipment $r) => in_array($r->status, [ShipmentStatus::RETURNING, ShipmentStatus::RETURNED], true) && $r->lead !== null
                            && StockReservation::query()->where('lead_id', $r->lead_id)->whereIn('status', [StockReservation::AWAITING_RETURN, StockReservation::SHIPPED, StockReservation::HELD])->exists())
                        ->requiresConfirmation()->modalDescription('Tandai bila paket retur sudah diterima kembali dan barangnya layak jual. Stok barang di paket ini dikembalikan.')
                        ->action(fn (Shipment $record) => app(Stock::class)->returnReceived($record->lead, auth()->user()) > 0
                            ? Notification::make()->title('Stok dikembalikan')->success()->send()
                            : Notification::make()->title('Tidak ada stok yang perlu dikembalikan')->warning()->send()),
                    // The row's own parcel (not the lead's newest): rules in Shipment::cancellable() / deletable().
                    ShipmentActions::correctPayment(),
                    ShipmentActions::cancelShipment(fn (Action $action) => $action->getRecord(), 'cancel')->label('Batalkan'),
                    ShipmentActions::deleteShipment('delete'),
                ])->label('Aksi lain')->icon(Heroicon::EllipsisVertical)->color('gray')->tooltip('Aksi lain'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('printSelected')->label('Cetak label terpilih')->icon(Heroicon::OutlinedPrinter)
                        ->schema([self::packingToggle()])
                        ->action(fn (Collection $records, array $data, $livewire) => self::printNow($records->sortBy('created_at')->values(), $livewire, (bool) ($data['packing_list'] ?? false)))
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('markPrintedBulk')->label('Tandai sudah dicetak')->icon(Heroicon::OutlinedCheck)
                        ->action(fn (Collection $records) => self::mark($records, true))->deselectRecordsAfterCompletion(),
                    BulkAction::make('markUnprintedBulk')->label('Tandai belum dicetak')->icon(Heroicon::OutlinedArrowUturnLeft)
                        ->action(fn (Collection $records) => self::mark($records, false))->deselectRecordsAfterCompletion(),
                    BulkAction::make('copyAwbsSelected')->label('Salin daftar resi terpilih')->icon(Heroicon::OutlinedClipboardDocumentList)
                        ->visible(fn ($livewire) => self::onPickupFailedTab($livewire))
                        ->modalHeading('Daftar resi gagal dijemput')->modalSubmitAction(false)->modalCancelActionLabel('Tutup')
                        ->schema(fn (Collection $records) => [self::awbListView($records)]),
                    BulkAction::make('copyCourierSelected')->label('Salin data untuk kurir (terpilih)')->icon(Heroicon::OutlinedClipboardDocumentList)
                        ->visible(fn ($livewire) => self::onDeliveryFailedTab($livewire))
                        ->modalHeading('Data paket untuk kurir')->modalSubmitAction(false)->modalCancelActionLabel('Tutup')
                        ->schema(fn (Collection $records) => [self::courierView($records)]),
                    ShipmentActions::bulkCancel(),
                    ShipmentActions::bulkDelete(),
                ]),
            ])
            ->emptyStateHeading(fn ($livewire) => match (true) {
                self::onPickupFailedTab($livewire) => 'Tidak ada paket yang gagal dijemput.',
                ($livewire->activeTab ?? null) === 'returning' => 'Tidak ada retur dalam perjalanan.',
                self::onDeliveryFailedTab($livewire) => 'Tidak ada paket yang gagal diantar.',
                default => 'Tidak ada kiriman di sini',
            })
            ->paginated([25, 50, 100]);
    }

    /** One box for resi, order numbers (ours and the provider's) and the buyer's name or phone. */
    public static function search(Builder $query, string $search): Builder
    {
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($search))).'%';

        return $query->where(fn (Builder $q) => $q->whereRaw("lower(coalesce(awb, '')) like ? escape '!'", [$like])
            ->orWhereRaw("lower(coalesce(provider_order_no, '')) like ? escape '!'", [$like])
            ->orWhereRaw("lower(coalesce(client_order_no, '')) like ? escape '!'", [$like])
            ->orWhereHas('lead', fn (Builder $l) => LeadSearch::apply($l, $search, ['name' => 'leads.name', 'email' => null, 'phone' => 'leads.phone'])));
    }

    /** Under the order number: date, who made it, COD or transfer, and "Lacak". */
    public static function orderBlock(Shipment $r, string $tz): HtmlString
    {
        $rp = fn (?int $v) => 'Rp'.number_format((int) $v, 0, ',', '.');
        $by = $r->automatic ? 'Otomatis' : ($r->manual() ? 'Resi dihubungkan' : ($r->lead?->owner?->name ?? null));
        $pay = $r->is_cod
            ? '<span class="jl-pill jl-pill-cod">COD '.e($rp($r->cod_amount)).'</span>'
            : '<span class="jl-pill">Transfer'.($r->lead && ($t = LinkPayment::leadTotal($r->lead)) ? ' · Total '.e($rp($t)) : '').'</span>';
        $track = filled($r->awb) ? '<a class="jl-link" href="'.e(StageAutomation::trackingUrl($r->courier, (string) $r->awb)).'" target="_blank" rel="noopener">Lacak</a>' : '';

        return new HtmlString('<span class="jl-block">'
            .'<span>'.e($r->created_at?->timezone($tz)->translatedFormat('d M Y H:i') ?? '-').'</span>'
            .($by ? '<span class="jl-muted">oleh '.e($by).'</span>' : '')
            .'<span class="jl-row">'.$pay.$track.'</span></span>');
    }

    /** Under the status badge: when it last changed, the pickup plan, and what needs a look (stale tracking, place). */
    public static function statusBlock(Shipment $r, string $tz): ?HtmlString
    {
        $lines = [];

        if ($r->waitingBalance()) {
            $lines[] = e((string) $r->error);
        } elseif ($t = self::statusTime($r)) {
            $lines[] = e($t->timezone($tz)->translatedFormat('d M H:i'));
        }

        if ($r->state !== Shipment::CANCELLED && $r->final_at === null && ! in_array($r->status, Shipment::DELIVERY_PROBLEM, true)) {
            if ($at = data_get($r->request, 'pickup_time')) {
                $lines[] = 'Jemput '.e(Carbon::parse($at)->timezone($tz)->translatedFormat('d M H:i'));
            } elseif (data_get($r->request, 'shipment_type') === 'DROP') {
                $lines[] = 'Antar ke agen';
            }
        }

        if ($r->trackingStale()) {
            $lines[] = '<span class="jl-warn">⚠ Lebih dari '.Shipment::STALE_TRACKING_HOURS.' jam tanpa pembaruan</span>';
        }

        $place = $r->lead?->provider_location_state;

        if ($place !== null && $place !== ProviderLocations::EXACT && isset(ProviderLocations::LABELS[$place]) && in_array($r->state, [Shipment::FAILED, Shipment::PENDING], true)) {
            $lines[] = '<span class="jl-warn">Lokasi '.e(config('carriers.labels.everpro')).': '.e(ProviderLocations::LABELS[$place]).'</span>';
        }

        return $lines === [] ? null : new HtmlString('<span class="jl-block">'.implode('', array_map(fn ($l) => '<span>'.$l.'</span>', $lines)).'</span>');
    }

    /** Under the buyer's name: phone, the address on two lines, and "Buka lead". */
    public static function recipientBlock(Shipment $r): ?HtmlString
    {
        if ($r->lead === null) {
            return null;
        }

        $address = trim((string) $r->lead->shipping_address);

        return new HtmlString('<span class="jl-block">'
            .(filled($r->lead->phone) ? '<span>'.e($r->lead->phone).'</span>' : '')
            .($address !== '' ? '<span class="jl-clamp2" title="'.e($address).'">'.e($address).'</span>' : '')
            .'<a class="jl-link" href="'.e(LeadResource::getUrl('edit', ['record' => $r->lead_id])).'">Buka lead</a></span>');
    }

    /** Under the products: weight, the order's value and the provider's fees. */
    public static function parcelBlock(Shipment $r): ?HtmlString
    {
        $rp = fn (?int $v) => 'Rp'.number_format((int) $v, 0, ',', '.');
        $lines = array_filter([
            $r->weight_grams ? number_format($r->weight_grams / 1000, $r->weight_grams % 1000 === 0 ? 0 : 1, ',', '.').' kg' : null,
            $r->lead && ($t = LinkPayment::leadTotal($r->lead)) ? 'Harga '.$rp($t) : null,
            implode(' · ', self::fees($r)) ?: null,
        ]);

        return $lines === [] ? null : new HtmlString('<span class="jl-block">'.implode('', array_map(fn ($l) => '<span>'.e($l).'</span>', $lines)).'</span>');
    }

    /** Under the resi: the provider's order number and whether the label was printed (by whom, how often). */
    public static function courierBlock(Shipment $r, string $tz): HtmlString
    {
        $printed = match (true) {
            ! $r->printable() => null,
            $r->printed_at !== null => 'Label dicetak '.$r->printed_at->timezone($tz)->translatedFormat('d M H:i')
                .($r->printer?->name ? ' · '.$r->printer->name : '').($r->print_count > 1 ? ' · '.$r->print_count.'x' : ''),
            default => 'Label belum dicetak',
        };

        return new HtmlString('<span class="jl-block">'
            .(filled($r->provider_order_no) && filled($r->awb) ? '<span class="jl-muted">No. order '.e(config('carriers.labels.'.$r->provider, 'Everpro')).': '.e($r->provider_order_no).'</span>' : '')
            .($printed ? '<span class="'.($r->printed_at ? 'jl-muted' : 'jl-warn').'">'.e($printed).'</span>' : '')
            .'</span>');
    }

    public static function onPickupFailedTab(mixed $livewire): bool
    {
        return ($livewire->activeTab ?? null) === 'pickup_failed';
    }

    /**
     * The "Gagal antar" card, and "Retur dalam perjalanan" (Prompt BC): both show the phone, the courier's reason and
     * the CS follow-up, so a return in transit can still be followed up (Catat tindak lanjut).
     */
    public static function onDeliveryFailedTab(mixed $livewire): bool
    {
        return in_array($livewire->activeTab ?? null, ['delivery_failed', 'returning'], true);
    }

    /** The modal body of "Salin data untuk kurir". */
    public static function courierView(Collection $shipments): View
    {
        $shipments = \Illuminate\Database\Eloquent\Collection::make($shipments->all())->loadMissing('lead');

        return View::make('filament.shipments.awb-list')->viewData(DeliveryFailures::courierData($shipments, app(CurrentTenant::class)->get()?->timezone ?: 'Asia/Jakarta'));
    }

    /** "hari ini", "kemarin", "3 hari": calendar days in the agency's time zone since the failed pickup. */
    public static function daysAgo(Carbon $at, string $tz): string
    {
        $days = (int) $at->copy()->timezone($tz)->startOfDay()->diffInDays(now($tz)->startOfDay());

        return match (true) {
            $days <= 0 => 'hari ini',
            $days === 1 => 'kemarin (1 hari)',
            default => $days.' hari',
        };
    }

    /**
     * The text to paste to the courier: one line per parcel (resi, courier, buyer's name, date of the failed
     * pickup), grouped by courier. Never a phone number or an address.
     *
     * @param  iterable<Shipment>  $shipments
     */
    public static function awbList(iterable $shipments, string $tz): string
    {
        $groups = collect($shipments)->filter(fn (Shipment $s) => filled($s->awb))
            ->sortBy(fn (Shipment $s) => [$s->pickup_failed_at?->getTimestamp() ?? PHP_INT_MAX, $s->getKey()])
            ->groupBy(fn (Shipment $s) => $s->courier ?: 'Kurir lain')->sortKeys();

        return $groups->map(fn (Collection $rows, string $courier) => $courier.' ('.$rows->count().' paket)'."\n"
            .$rows->map(fn (Shipment $s) => implode(' · ', [
                $s->awb, $courier, $s->lead?->name ?: '-', 'gagal '.($s->pickup_failed_at?->timezone($tz)->format('d M Y') ?? '-'),
            ]))->implode("\n"))->implode("\n\n");
    }

    /** The modal body of "Salin daftar resi": the list in a read-only box and a Salin button. */
    public static function awbListView(iterable $shipments): View
    {
        return View::make('filament.shipments.awb-list')->viewData(self::awbListData($shipments));
    }

    /** @return array{text: string, count: int} */
    public static function awbListData(iterable $shipments): array
    {
        $tz = app(CurrentTenant::class)->get()?->timezone ?: 'Asia/Jakarta';
        $rows = collect($shipments);

        return ['text' => self::awbList($rows, $tz), 'count' => $rows->filter(fn (Shipment $s) => filled($s->awb))->count()];
    }

    /** "Salin daftar resi" (header of the Gagal dijemput tab): every parcel of the tab as filtered, or $records. */
    public static function copyAwbsAction(string $name, \Closure $records): Action
    {
        return Action::make($name)->label('Salin daftar resi')->icon(Heroicon::OutlinedClipboardDocumentList)->color('gray')
            ->modalHeading('Daftar resi gagal dijemput')->modalSubmitAction(false)->modalCancelActionLabel('Tutup')
            ->modalDescription('Satu baris per paket, dikelompokkan per kurir. Tanpa nomor HP dan alamat pembeli. Untuk sebagian saja, centang barisnya lalu pilih Salin daftar resi terpilih.')
            ->schema(fn () => [self::awbListView($records())]);
    }

    public static function packingToggle(): Toggle
    {
        return Toggle::make('packing_list')->label('Lembar pertama: daftar pengemasan')->default(true)
            ->helperText('Nama pembeli, produk, varian, jumlah, kurir, resi dan COD tiap paket, untuk cek sebelum diserahkan ke kurir.');
    }

    /** One PDF of the parcels' labels, opened in a new tab; the parcels printed move to "Sudah dicetak". */
    public static function printNow(Collection $shipments, $livewire, bool $packingList): void
    {
        $sheet = app(LabelSheet::class)->print($shipments->filter(fn (Shipment $s) => $s->printable())->values(), auth()->user(), $packingList);
        $printed = count($sheet['printed']);
        $skipped = $sheet['skipped'];
        $lines = array_map(fn ($s) => '• '.e($s['name']).': '.e($s['reason']), array_slice($skipped, 0, 20));

        if ($sheet['url'] !== null) {
            array_unshift($lines, '<a href="'.e($sheet['url']).'" target="_blank" style="text-decoration:underline">Buka PDF label</a>');
            $livewire->js('window.open('.json_encode($sheet['url']).', "_blank")');
        }

        Notification::make()->title("{$printed} label dicetak".($skipped !== [] ? ' · '.count($skipped).' dilewati' : ''))
            ->body($lines === [] ? null : new HtmlString(implode('<br>', $lines)))
            ->{$printed === 0 ? 'warning' : ($skipped === [] ? 'success' : 'warning')}()->persistent()->send();
    }

    public static function mark(Collection $shipments, bool $printed): void
    {
        $count = 0;

        foreach ($shipments as $shipment) {
            if (! $shipment->printable()) {
                continue;
            }

            $shipment->forceFill($printed
                ? ['printed_at' => $shipment->printed_at ?? now(), 'printed_by' => $shipment->printed_by ?? auth()->id()]
                : ['printed_at' => null, 'printed_by' => null])->save();
            $count++;
        }

        Notification::make()->title($count.' kiriman ditandai '.($printed ? 'sudah' : 'belum').' dicetak')->success()->send();
    }

    /** "Tas Badminton · Hitam · 2" (several products: each with its quantity). */
    public static function items(Shipment $shipment): string
    {
        $lead = $shipment->lead;

        if ($lead === null) {
            return '-';
        }

        $items = collect((array) $lead->order_items)->filter(fn ($i) => filled($i['name'] ?? null));

        if ($items->isEmpty()) {
            return implode(' · ', array_filter([$lead->property?->name, $lead->variant, $lead->quantity ? (string) $lead->quantity : null])) ?: '-';
        }

        return $items->map(fn ($i) => implode(' · ', array_filter([$i['name'], $i['variant'] ?? null, (string) ($i['quantity'] ?? 1)])))->implode('; ');
    }

    public static function status(Shipment $shipment): string
    {
        return match (true) {
            $shipment->state === Shipment::FAILED => 'Resi gagal dibuat',
            $shipment->waitingBalance() => 'Menunggu saldo',
            $shipment->state === Shipment::PENDING => filled($shipment->error) ? 'Belum berhasil dibuat' : 'Sedang dibuat',
            $shipment->state === Shipment::ORDERED => filled($shipment->error) ? 'Nomor resi belum terbit' : 'Menunggu nomor resi',
            $shipment->state === Shipment::CANCELLED => 'Dibatalkan',
            $shipment->printable() && $shipment->label_path === null && $shipment->label_failed_at !== null && $shipment->printed_at === null => 'Label belum tersedia',
            default => ShipmentStatus::label($shipment->status ?? ShipmentStatus::AWB_CREATED),
        };
    }

    private static function statusTime(Shipment $shipment): ?Carbon
    {
        $last = collect((array) $shipment->events)->last();

        return filled($last['at'] ?? null) ? Carbon::parse($last['at']) : ($shipment->tracked_at ?? $shipment->updated_at);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListShipments::route('/'),
        ];
    }
}
