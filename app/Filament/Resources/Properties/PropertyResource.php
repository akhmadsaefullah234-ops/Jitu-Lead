<?php

namespace App\Filament\Resources\Properties;

use App\Digital\DigitalAccesses;
use App\Enums\PropertyKind;
use App\Filament\Resources\Properties\Pages\EditProperty;
use App\Filament\Resources\Properties\Pages\ManageProperties;
use App\Models\Property;
use App\Models\Store;
use App\Shipping\Regions;
use App\Shipping\ShippingPromos;
use App\Store\ProductImages;
use App\Store\Stock;
use App\Support\CurrentTenant;
use App\Support\Industry;
use App\Welcome\WelcomeFields;
use App\Welcome\WelcomeSettings;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PropertyResource extends Resource
{
    protected static ?string $model = Property::class;

    protected static ?int $navigationSort = 9;

    /** Sidebar group (App\Providers\Filament\AppPanelProvider::navigationGroups). */
    protected static string|\UnitEnum|null $navigationGroup = 'Pemasaran';

    public const STATUSES = ['available' => 'Tersedia', 'booked' => 'Dibooking', 'sold' => 'Terjual'];

    /** The same statuses in shop words */
    public const RETAIL_STATUSES = ['available' => 'Tersedia', 'booked' => 'Stok menipis', 'sold' => 'Habis'];

    // The catalogue holds properties or products depending on the agency's industry (config/industries.php).
    public static function getNavigationLabel(): string
    {
        return Industry::t('catalog');
    }

    public static function getModelLabel(): string
    {
        return Industry::t('catalog_item');
    }

    public static function getPluralModelLabel(): string
    {
        return Industry::t('catalog_item');
    }

    public static function getNavigationIcon(): string
    {
        return Industry::t('catalog_icon');
    }

    private static function isProperty(): bool
    {
        return Industry::current()->key === 'properti';
    }

    /** @return array<string, string> */
    public static function statuses(): array
    {
        return self::isProperty() ? self::STATUSES : self::RETAIL_STATUSES;
    }

    /**
     * On the product page the details and "Iklan & promo" are two tabs of one form: each tab shows its own fields,
     * and saving from either keeps the other's. The create dialog shows both.
     */
    public static function form(Schema $schema): Schema
    {
        $property = self::isProperty();
        // Digital products are never shipped: no weight, size or shipping promo, but the link the paid buyer opens.
        $shipped = ! $property && Industry::current()->key !== 'digital';
        $onTab = fn (bool $promo) => fn ($livewire) => ! $livewire instanceof EditProperty || ($livewire->activeRelationManager === EditProperty::PROMO) === $promo;

        return $schema->components([
            Grid::make(2)->columnSpanFull()->visible($onTab(false))->dehydratedWhenHidden()->schema([
                Select::make('kind')->label('Jenis')->options(PropertyKind::class)->required()->default(PropertyKind::Primary->value)->visible($property),
                TextInput::make('name')->label(Industry::t('catalog_item_name'))->required()->maxLength(120),
                TextInput::make('property_type')->label($property ? 'Tipe' : 'Kategori')
                    ->placeholder($property ? 'Rumah, Apartemen, Ruko, Tanah' : 'Kaos, Hijab, Skincare')->maxLength(40),
                TextInput::make('location')->label('Lokasi')->maxLength(120)->visible($property),
                TextInput::make('developer')->label('Developer (primary)')->maxLength(120)->visible($property),
                TextInput::make('price_from')->label($property ? 'Harga mulai (Rp)' : 'Harga (Rp)')->numeric()->minValue(0)->prefix('Rp'),
                Select::make('status')->label($property ? 'Status' : 'Stok')->options(self::statuses())->default('available')->required(),
                // Shipping cost is counted from these (Pengaturan > Pengiriman)
                TextInput::make('weight_grams')->label('Berat (gram)')->numeric()->integer()->minValue(1)->maxValue(1000000)->suffix('g')->visible($shipped)
                    ->helperText('Berat siap kirim, termasuk kemasan. Kosong = berat bawaan di pengaturan Pengiriman.'),
                Grid::make(3)->columnSpanFull()->visible($shipped)->schema([
                    TextInput::make('length_cm')->label('Panjang (cm)')->numeric()->integer()->minValue(1)->maxValue(1000),
                    TextInput::make('width_cm')->label('Lebar (cm)')->numeric()->integer()->minValue(1)->maxValue(1000),
                    TextInput::make('height_cm')->label('Tinggi (cm)')->numeric()->integer()->minValue(1)->maxValue(1000),
                ]),
                TextInput::make('access_url')->label('Tautan akses produk')->url()->maxLength(500)->placeholder('https://...')->columnSpanFull()
                    ->visible(! $property && ! $shipped)
                    ->helperText('Tautan unduhan, kelas, atau grup yang dibuka pembeli setelah lunas, bila produk tidak punya berkas. Tidak pernah dibaca AI; pembeli menerima tautan bertanda tangan yang berlaku terbatas.'),
                FileUpload::make('access_file_path')->label('Berkas produk (HTML, ZIP, atau PDF)')->columnSpanFull()
                    ->visible(! $property && ! $shipped)
                    ->disk('digital')->directory(fn () => (string) app(CurrentTenant::class)->id())->visibility('private')
                    ->acceptedFileTypes(DigitalAccesses::FILE_MIMES)->rules(['extensions:'.implode(',', DigitalAccesses::FILE_EXTENSIONS)])
                    ->maxSize(DigitalAccesses::FILE_MAX_KB)->storeFileNamesIn('access_file_name')->downloadable(false)->openable(false)->previewable(false)
                    ->helperText('Disimpan privat, tidak bisa dibuka lewat alamat langsung. Pembeli mengunduhnya dari halaman aksesnya; berkas HTML diberi teks lisensi pembeli di penanda data-lic="{{LISENSI}}". Maks 10 MB.'),
                TextInput::make('access_days')->label('Masa akses')->numeric()->integer()->minValue(1)->maxValue(DigitalAccesses::MAX_DAYS)->suffix('hari')
                    ->visible(! $property && ! $shipped)->placeholder((string) DigitalAccesses::DEFAULT_DAYS)->helperText('Kosong = '.DigitalAccesses::DEFAULT_DAYS.' hari.'),
                TextInput::make('access_max_downloads')->label('Batas unduhan per pembeli')->numeric()->integer()->minValue(1)->maxValue(DigitalAccesses::MAX_DOWNLOADS)
                    ->visible(! $property && ! $shipped)->placeholder((string) DigitalAccesses::DEFAULT_DOWNLOADS)->helperText('Kosong = '.DigitalAccesses::DEFAULT_DOWNLOADS.' kali.'),
                KeyValue::make('details')->label('Rincian tambahan')->keyLabel('Nama')->valueLabel('Isi')
                    ->helperText($property ? 'Contoh: luas tanah, luas bangunan, sertifikat.' : 'Contoh: ukuran, warna, bahan, berat.')->columnSpanFull(),
            ]),
            self::storeSection($onTab(false), ! $property),
            Section::make('Iklan & promo')->columnSpanFull()->columns(2)->visible($onTab(true))->dehydratedWhenHidden()
                ->heading(fn ($livewire) => $livewire instanceof EditProperty ? null : 'Iklan & promo')
                ->schema([
                    TextInput::make('compare_price')->label('Harga coret (Rp)')->numeric()->minValue(0)->prefix('Rp')
                        ->helperText('Opsional. Harga normal sebelum promo, ditampilkan dicoret; harga di tab Detail menjadi harga promo.')
                        ->rule(fn (Get $get) => function (string $attribute, mixed $value, \Closure $fail) use ($get) {
                            if (filled($value) && filled($get('price_from')) && (int) $value <= (int) $get('price_from')) {
                                $fail('Harga coret harus lebih tinggi dari harga.');
                            }
                        }),
                    TextInput::make('promo_text')->label('Teks promo')->maxLength(300)->columnSpanFull()
                        ->placeholder($property ? 'Free biaya KPR dan AJB sampai akhir bulan' : 'Diskon 30% minggu ini, gratis ongkir Pulau Jawa')
                        ->helperText('Opsional. AI menyebutnya saat membahas harga '.Industry::t('catalog_item').' ini.'),
                    WelcomeFields::helpers(Textarea::make('welcome_text')->label('Teks sambutan WhatsApp formulir')->rows(4)->maxLength(1000)->columnSpanFull()->live(debounce: 500)
                        ->placeholder(fn () => WelcomeSettings::builtIn(app(CurrentTenant::class)->get()))
                        ->helperText('Opsional. Dipakai pesan sambutan formulir yang tidak punya teks sendiri, untuk pembeli '.Industry::t('catalog_item').' ini. Klik variabel di bawah untuk menyisipkannya; {jawaban:kunci} mengambil jawaban field formulir.'), 'welcome_text', fn () => null),
                    Text::make(fn (Get $get) => 'Contoh yang diterima pembeli (data contoh): '."\n".WelcomeFields::example(filled($get('welcome_text')) ? (string) $get('welcome_text') : WelcomeSettings::builtIn(app(CurrentTenant::class)->get())))
                        ->extraAttributes(['style' => 'white-space:pre-line;padding:.6rem .8rem;border-radius:.5rem;background:rgba(37,211,102,.08);border:1px solid rgba(37,211,102,.25)'])->columnSpanFull(),
                    // Taken off every shipping quote that holds this product: the AI, the recorded order and "Buat resi"
                    Repeater::make('shipping_promos')->label('Promo ongkir')->columnSpanFull()->visible($shipped)->defaultItems(0)
                        ->addActionLabel('Tambah promo ongkir')->columns(2)->collapsible()
                        ->itemLabel(fn (array $state) => ($rule = ShippingPromos::rules([$state])[0] ?? null) ? ShippingPromos::describe($rule, 'produk ini') : null)
                        ->helperText('Opsional. Dipotong otomatis dari ongkir saat AI cek ongkir, saat pesanan dicatat, dan di Buat resi. Bila ada beberapa promo, dipakai satu yang paling hemat.')
                        ->schema([
                            Select::make('type')->label('Jenis promo')->options(ShippingPromos::TYPES)->default('discount')->required()->live(),
                            TextInput::make('amount')->label(fn (Get $get) => $get('type') === 'cap' ? 'Ongkir maksimal' : 'Potongan')->numeric()->integer()->minValue(1)->prefix('Rp')
                                ->required(fn (Get $get) => $get('type') !== 'free')->visible(fn (Get $get) => $get('type') !== 'free'),
                            Select::make('area')->label('Tujuan')->options(ShippingPromos::AREAS)->default('all')->required()->live(),
                            Select::make('provinces')->label('Provinsi')->multiple()->options(array_combine(array_keys(Regions::PROVINCES), array_keys(Regions::PROVINCES)))
                                ->required(fn (Get $get) => $get('area') === 'provinces')->visible(fn (Get $get) => $get('area') === 'provinces'),
                            TextInput::make('min_quantity')->label('Minimal jumlah')->numeric()->integer()->minValue(1)->default(1)->suffix('pcs'),
                            TextInput::make('label')->label('Nama promo (opsional)')->maxLength(120)->placeholder('Promo Tas Badminton luar Jawa'),
                        ]),
                    TagsInput::make('ad_keywords')->label('Pengenal iklan')->columnSpanFull()->placeholder('Ketik lalu Enter')
                        ->splitKeys([','])->nestedRecursiveRules(['string', 'max:120'])
                        ->helperText('Kata kunci, potongan teks sapaan iklan, atau ID iklan Meta (angka). Chat dari iklan atau pesan pertama yang memuatnya otomatis ditandai menanyakan '.Industry::t('catalog_item').' ini, mis. "badminton", "capra", "selempang", atau 120210000000001.'),
                ]),
        ])->columns(2);
    }

    /**
     * Toko online (Prompt AA): whether and how the product shows on the agency's store, its photos, its colours or
     * sizes with their own price and stock, and its stock count. Shown once the platform owner switched the store on.
     * A stock left empty is unlimited; a number is counted down by every order (store, chat, form) and back on cancel.
     */
    private static function storeSection(\Closure $onDetails, bool $shop): Section
    {
        $enabled = fn () => $shop && (bool) Store::current()?->enabled;

        return Section::make('Toko online')->columnSpanFull()->columns(2)->collapsible()
            ->visible(fn ($livewire) => $enabled() && $onDetails($livewire))->dehydratedWhenHidden()
            ->description('Foto, varian, dan stok untuk toko online. Stok kosong = tanpa batas; angka = dikurangi otomatis tiap pesanan (toko, chat, formulir) dan kembali saat batal.')
            ->schema([
                Toggle::make('store_visible')->label('Tampilkan di toko')->live(),
                Toggle::make('store_featured')->label('Unggulan di beranda'),
                TextInput::make('slug')->label('Alamat halaman')->maxLength(120)->prefix('/produk/')
                    ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')->helperText('Kosong = dibuat dari nama produk.')
                    ->unique(Property::class, 'slug', ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('tenant_id', app(CurrentTenant::class)->id())),
                TextInput::make('stock')->label('Stok')->numeric()->integer()->minValue(0)->maxValue(1000000)->suffix('pcs')
                    ->helperText('Untuk produk tanpa varian. Kosong = tanpa batas.'),
                Textarea::make('store_description')->label('Deskripsi di toko')->rows(5)->maxLength(5000)->columnSpanFull()
                    ->helperText('Teks biasa; baris baru dipertahankan.'),
                Repeater::make('images')->label('Foto produk')->relationship()->orderColumn('position')->reorderable()->columnSpanFull()
                    ->defaultItems(0)->maxItems(12)->addActionLabel('Tambah foto')->grid(3)
                    ->schema([
                        FileUpload::make('path')->label('Foto')->image()->required()->disk('public')->visibility('public')->maxSize(8192)
                            ->saveUploadedFileUsing(fn ($file) => ProductImages::store($file)),
                        TextInput::make('alt')->label('Keterangan foto')->maxLength(150),
                    ])->helperText('Foto diperkecil otomatis (maks 1200 px) dan dibuat versi kecil untuk daftar produk.'),
                Repeater::make('variants')->label('Varian (warna, ukuran)')->relationship()->orderColumn('position')->reorderable()->columnSpanFull()
                    ->defaultItems(0)->maxItems(50)->addActionLabel('Tambah varian')->columns(3)->collapsible()
                    ->itemLabel(fn (array $state) => filled($state['name'] ?? null) ? $state['name'].(isset($state['stock']) && $state['stock'] !== '' && $state['stock'] !== null ? ' · stok '.$state['stock'] : '') : null)
                    ->schema([
                        TextInput::make('name')->label('Nama varian')->required()->maxLength(80)->placeholder('Hitam / XL'),
                        TextInput::make('sku')->label('SKU')->maxLength(60),
                        Toggle::make('active')->label('Aktif')->default(true)->inline(false),
                        TextInput::make('price')->label('Harga')->numeric()->integer()->minValue(0)->prefix('Rp')->helperText('Kosong = harga produk.'),
                        TextInput::make('compare_price')->label('Harga coret')->numeric()->integer()->minValue(0)->prefix('Rp'),
                        TextInput::make('stock')->label('Stok')->numeric()->integer()->minValue(0)->maxValue(1000000)->suffix('pcs')->helperText('Kosong = tanpa batas.'),
                    ])->helperText('Bila ada varian, pembeli memilih varian dan stok dihitung per varian.'),
            ]);
    }

    public static function table(Table $table): Table
    {
        $property = self::isProperty();

        return $table->defaultSort('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('variants')->withCount([
                'knowledgeItems as knowledge_count',
                'followUpRules as follow_ups_count' => fn ($q) => $q->where('active', true),
            ]))
            ->recordUrl(fn (Property $r) => self::getUrl('edit', ['record' => $r]))
            ->columns([
                TextColumn::make('name')->label('Nama')->searchable()->weight('bold')->description(fn (Property $r) => $r->developer),
                TextColumn::make('kind')->label('Jenis')->badge()->visible($property),
                TextColumn::make('property_type')->label($property ? 'Tipe' : 'Kategori')->toggleable(),
                TextColumn::make('location')->label('Lokasi')->searchable()->toggleable()->visible($property),
                TextColumn::make('weight_grams')->label('Berat')->suffix(' g')->toggleable()->visible(! $property),
                TextColumn::make('price_from')->label($property ? 'Harga mulai' : 'Harga')->money('IDR', locale: 'id')->sortable()
                    ->description(fn (Property $r) => $r->compare_price ? 'Coret: Rp '.number_format((int) $r->compare_price, 0, ',', '.') : null),
                TextColumn::make('ad_keywords')->label('Pengenal iklan')->badge()->limitList(3)->toggleable(),
                TextColumn::make('knowledge_count')->label('Pengetahuan')->alignCenter()->toggleable()
                    ->formatStateUsing(fn ($state) => $state ?: '-')
                    ->url(fn (Property $r) => self::getUrl('edit', ['record' => $r, 'relation' => EditProperty::KNOWLEDGE])),
                TextColumn::make('follow_ups_count')->label('Follow-up')->alignCenter()->toggleable()
                    ->tooltip('Aturan follow-up aktif khusus '.Industry::t('catalog_item').' ini')
                    ->formatStateUsing(fn ($state) => $state ?: '-')
                    ->url(fn (Property $r) => self::getUrl('edit', ['record' => $r, 'relation' => EditProperty::FOLLOW_UPS])),
                TextColumn::make('stock_left')->label('Sisa stok')->alignCenter()->toggleable()
                    ->visible(fn () => ! $property && (bool) Store::current()?->enabled)
                    ->state(fn (Property $r) => self::stockLeft($r))
                    ->badge()->color(fn ($state) => $state === 'Habis' ? 'danger' : (str_starts_with((string) $state, 'Menipis') ? 'warning' : 'gray')),
                TextColumn::make('status')->label($property ? 'Status' : 'Stok')->badge()
                    ->formatStateUsing(fn (string $state) => self::statuses()[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'available' => 'success', 'booked' => 'warning', default => 'gray'
                    }),
            ])->filters([
                SelectFilter::make('kind')->label('Jenis')->options(PropertyKind::class)->visible($property),
                SelectFilter::make('status')->label($property ? 'Status' : 'Stok')->options(self::statuses()),
            ])->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    /** "∞", "12", "Menipis: 2", "Habis"; for a product with variants the sum of its counted variants. */
    public static function stockLeft(Property $product): string
    {
        $variants = $product->relationLoaded('variants') ? $product->variants : $product->variants()->get();
        $active = $variants->where('active', true);

        if ($active->isNotEmpty()) {
            if ($active->contains(fn ($v) => $v->stock === null)) {
                return '∞';
            }
            $left = (int) $active->sum('stock');
        } elseif ($product->stock === null) {
            return '∞';
        } else {
            $left = (int) $product->stock;
        }

        return $left <= 0 ? 'Habis' : ($left <= Stock::threshold() ? 'Menipis: '.$left : (string) $left);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageProperties::route('/'),
            'edit' => EditProperty::route('/{record}/edit'),
        ];
    }
}
