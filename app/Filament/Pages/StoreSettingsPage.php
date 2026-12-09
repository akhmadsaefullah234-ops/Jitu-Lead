<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Filament\Concerns\InSettingsAndTools;
use App\Filament\Resources\Properties\PropertyResource;
use App\Filament\Resources\StoreCustomers\StoreCustomerResource;
use App\Filament\Resources\StoreOrders\StoreOrderResource;
use App\Models\ProductVariant;
use App\Models\Property;
use App\Models\Store;
use App\Store\PageCache;
use App\Store\ProductImages;
use App\Store\StoreSettings;
use App\Support\CurrentTenant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor;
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

/**
 * Pengaturan & Alat > Toko online (Prompt AA): the agency's brand, texts, colours, ways of paying, low-stock mark and
 * static pages. Shown only once the platform owner switched the agency's store on; the switch and the domains are
 * the platform owner's (/admin > Agensi > Toko online).
 */
class StoreSettingsPage extends Page
{
    use InSettingsAndTools;

    protected string $view = 'filament.pages.store-settings';

    protected static ?string $slug = 'toko-online';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static ?string $navigationLabel = 'Toko online';

    protected static ?string $title = 'Toko online';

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
        $store = Store::current();
        $pages = [];

        foreach (array_keys(StoreSettings::PAGES) as $key) {
            $own = (array) (((array) $store->pages)[$key] ?? []);
            $pages['page_'.$key.'_title'] = $own['title'] ?? null;
            $pages['page_'.$key.'_html'] = $own['html'] ?? null;
        }

        $this->form->fill(array_replace((new StoreSettings($store))->toArray(), (array) $store->settings) + $pages);
    }

    public function form(Schema $schema): Schema
    {
        $pages = [];

        foreach (StoreSettings::PAGES as $key => $label) {
            $pages[] = Section::make($label)->collapsed()->schema([
                TextInput::make('page_'.$key.'_title')->label('Judul')->maxLength(80)->placeholder($label),
                RichEditor::make('page_'.$key.'_html')->label('Isi')->toolbarButtons([['bold', 'italic', 'link'], ['bulletList', 'orderedList']])
                    ->helperText('Kosong = teks bawaan. Hanya tebal, miring, daftar, dan tautan yang ditampilkan.'),
            ]);
        }

        return $schema->statePath('data')->components([
            Section::make('Alamat toko')->schema([
                Text::make(fn () => new HtmlString(($url = Store::current()?->url()) ? 'Toko Anda: <a href="'.e($url).'" target="_blank" rel="noopener" style="text-decoration:underline">'.e($url).'</a>' : 'Alamat toko belum diatur pengelola.')),
                Text::make('Domain sendiri dan saklar toko diatur pengelola JITU LEAD. Produk tampil di toko setelah dicentang "Tampilkan di toko" di halaman produknya.'),
            ]),
            Section::make('Merek')->columns(2)->schema([
                TextInput::make('brand')->label('Nama toko')->maxLength(60),
                TextInput::make('tagline')->label('Slogan')->maxLength(120),
                FileUpload::make('logo')->label('Logo')->image()->disk('public')->visibility('public')->maxSize(4096)
                    ->saveUploadedFileUsing(fn ($file) => ProductImages::storeLogo($file)),
                FileUpload::make('hero_image')->label('Gambar beranda')->image()->disk('public')->visibility('public')->maxSize(8192)
                    ->saveUploadedFileUsing(fn ($file) => ProductImages::storeBanner($file)),
                ColorPicker::make('color_primary')->label('Warna utama')->regex('/^#[0-9a-fA-F]{6}$/'),
                ColorPicker::make('color_accent')->label('Warna aksen (harga, tombol)')->regex('/^#[0-9a-fA-F]{6}$/'),
                TextInput::make('hero_title')->label('Judul beranda')->maxLength(80),
                TextInput::make('announcement')->label('Pengumuman di atas halaman')->maxLength(120)->placeholder('Gratis ongkir Pulau Jawa minggu ini'),
                Textarea::make('hero_text')->label('Teks beranda')->rows(2)->maxLength(300)->columnSpanFull(),
                TextInput::make('whatsapp')->label('Nomor WhatsApp toko')->maxLength(20)->placeholder('0812xxxxxxxx')->helperText('Kosong = nomor utama agensi.'),
                TextInput::make('footer')->label('Teks kaki halaman')->maxLength(200),
            ]),
            Section::make('Pembayaran dan stok')->columns(2)->schema([
                Toggle::make('transfer')->label('Terima transfer'),
                Toggle::make('cod')->label('Terima COD'),
                Toggle::make('cod_confirm')->label('COD perlu konfirmasi WhatsApp')
                    ->helperText('Disarankan. Pesanan COD baru diproses setelah pembeli membalas OK di WhatsApp; melindungi dari pesanan COD palsu.'),
                TextInput::make('cod_max_total')->label('Total maksimal COD')->numeric()->integer()->minValue(0)->prefix('Rp')->helperText('Kosong = tanpa batas.'),
                TextInput::make('low_stock')->label('Peringatan stok menipis')->numeric()->integer()->minValue(0)->maxValue(1000)->suffix('pcs')
                    ->helperText('Admin diberi tahu saat stok produk atau varian mencapai angka ini.'),
                Toggle::make('show_stock_count')->label('Tampilkan sisa stok saat menipis'),
                Text::make('Rekening bank, kode unik, dan batas waktu bayar memakai Pengaturan & Alat > Pembayaran. Ongkir dan promo ongkir memakai Pengaturan pengiriman dan promo ongkir produk.')->columnSpanFull(),
            ]),
            Section::make('Stok menipis')->schema([
                Text::make(fn () => new HtmlString(self::lowStockList())),
            ]),
            Section::make('Halaman informasi')->description('Tentang, kontak, pengiriman, pengembalian, dan privasi.')->schema($pages),
        ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $store = Store::current();
        $settings = [];

        foreach (['brand', 'tagline', 'logo', 'hero_image', 'hero_title', 'hero_text', 'announcement', 'color_primary', 'color_accent', 'whatsapp', 'footer'] as $key) {
            $value = $state[$key] ?? null;
            $settings[$key] = is_array($value) ? (array_values($value)[0] ?? null) : (filled($value) ? trim((string) $value) : null);
        }

        foreach (['transfer', 'cod', 'cod_confirm', 'show_stock_count'] as $key) {
            $settings[$key] = (bool) ($state[$key] ?? false);
        }

        $settings['cod_max_total'] = filled($state['cod_max_total'] ?? null) ? (int) $state['cod_max_total'] : null;
        $settings['low_stock'] = filled($state['low_stock'] ?? null) ? (int) $state['low_stock'] : StoreSettings::DEFAULT_LOW_STOCK;
        $pages = [];

        foreach (array_keys(StoreSettings::PAGES) as $key) {
            $pages[$key] = array_filter(['title' => $state['page_'.$key.'_title'] ?? null, 'html' => $state['page_'.$key.'_html'] ?? null], 'filled');
        }

        $store->forceFill(['settings' => $settings, 'pages' => array_filter($pages)])->save();
        PageCache::bump($store->tenant_id);

        Notification::make()->title('Pengaturan toko disimpan')->success()->send();
    }

    /** Products and variants at or under the low-stock mark, with a link to each product. */
    public static function lowStockList(): string
    {
        $low = Store::current()?->settings()->lowStock() ?? StoreSettings::DEFAULT_LOW_STOCK;
        $rows = [];

        foreach (Property::query()->whereNotNull('stock')->where('stock', '<=', $low)->orderBy('stock')->limit(50)->get() as $p) {
            $rows[] = [$p, $p->name, (int) $p->stock];
        }

        foreach (ProductVariant::query()->with('product')->whereNotNull('stock')->where('stock', '<=', $low)->where('active', true)->orderBy('stock')->limit(50)->get() as $v) {
            $rows[] = [$v->product, trim($v->product?->name.' '.$v->name), (int) $v->stock];
        }

        if ($rows === []) {
            return 'Tidak ada stok yang menipis.';
        }

        return '<ul style="display:grid;gap:.25rem">'.implode('', array_map(fn ($r) => '<li><a style="text-decoration:underline" href="'
            .e(PropertyResource::getUrl('edit', ['record' => $r[0]])).'">'.e($r[1]).'</a>: '
            .($r[2] <= 0 ? '<strong style="color:#b91c1c">habis</strong>' : 'sisa '.$r[2]).'</li>', $rows)).'</ul>';
    }

    public function getSubheading(): ?string
    {
        return null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('orders')->label('Pesanan toko')->color('gray')->url(fn () => StoreOrderResource::getUrl()),
            Action::make('customers')->label('Pelanggan toko')->color('gray')->url(fn () => StoreCustomerResource::getUrl()),
            Action::make('save')->label('Simpan')->action('save'),
        ];
    }
}
