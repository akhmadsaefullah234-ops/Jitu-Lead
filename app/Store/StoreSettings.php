<?php

namespace App\Store;

use App\LandingPages\PageData;
use App\LandingPages\RichText;
use App\Models\AffiliateProgram;
use App\Models\Store;
use App\Store\Affiliates\ProgramSettings;

/**
 * What an agency sets for its store (Pengaturan & Alat > Toko online): brand, colours, texts, ways of paying, the
 * low-stock mark, and the static pages. Everything has a default, so a store the platform owner just switched on
 * already shows a working shop.
 */
final class StoreSettings
{
    public const DEFAULT_LOW_STOCK = 5;

    public const PAGES = [
        'tentang' => 'Tentang kami',
        'kontak' => 'Kontak',
        'pengiriman' => 'Pengiriman',
        'pengembalian' => 'Pengembalian',
        'privasi' => 'Kebijakan privasi',
    ];

    private const DEFAULTS = [
        'brand' => null,
        'tagline' => null,
        'logo' => null,
        'hero_image' => null,
        'hero_title' => null,
        'hero_text' => 'Belanja mudah, bayar transfer atau COD.',
        'announcement' => null,
        'color_primary' => '#111827',
        'color_accent' => '#dc2626',
        'whatsapp' => null,
        'footer' => null,
        'cod' => true,
        'transfer' => true,
        'cod_confirm' => true,
        'cod_max_total' => null,
        'low_stock' => self::DEFAULT_LOW_STOCK,
        'show_stock_count' => true,
    ];

    /** @var array<string, mixed> */
    private array $values;

    public function __construct(private Store $store)
    {
        $this->values = array_replace(self::DEFAULTS, array_filter((array) $store->settings, fn ($v) => $v !== null && $v !== ''));
    }

    public function brand(): string
    {
        return (string) ($this->values['brand'] ?: $this->store->tenant?->name ?: 'Toko');
    }

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function color(string $key): string
    {
        $value = (string) $this->values['color_'.$key];

        return preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? $value : self::DEFAULTS['color_'.$key];
    }

    public function logoUrl(): ?string
    {
        return filled($this->values['logo']) ? ProductImages::url((string) $this->values['logo']) : null;
    }

    public function heroImageUrl(): ?string
    {
        return filled($this->values['hero_image']) ? ProductImages::url((string) $this->values['hero_image']) : null;
    }

    /** The store's WhatsApp number (digits), else the agency's main number. */
    public function whatsapp(): string
    {
        return PageData::digits($this->values['whatsapp']) ?: PageData::agencyNumber();
    }

    /** @return list<string> the ways of paying the checkout offers, in this order */
    public function payments(): array
    {
        $list = array_keys(array_filter(['transfer' => (bool) $this->values['transfer'], 'cod' => (bool) $this->values['cod']]));

        return $list === [] ? ['transfer'] : $list;
    }

    /** COD orders wait for the buyer's OK on WhatsApp before they are packed (on unless the agency turns it off). */
    public function codNeedsConfirmation(): bool
    {
        return (bool) $this->values['cod_confirm'];
    }

    public function codMaxTotal(): ?int
    {
        return filled($this->values['cod_max_total']) && (int) $this->values['cod_max_total'] > 0 ? (int) $this->values['cod_max_total'] : null;
    }

    public function lowStock(): int
    {
        return max(0, (int) $this->values['low_stock']);
    }

    public function showsStockCount(): bool
    {
        return (bool) $this->values['show_stock_count'];
    }

    /** @return array{title: string, html: string} a static page; its built-in text until the agency writes its own */
    public function page(string $key): array
    {
        $own = (array) (((array) $this->store->pages)[$key] ?? []);
        $html = RichText::clean((string) ($own['html'] ?? ''));

        // Prompt AX: the privacy page always says what a store account keeps and how to delete it, also under the agency's own text.
        $html = $html !== '' ? $html.($key === 'privasi' ? $this->accountPrivacy().$this->affiliatePrivacy() : '') : $this->builtIn($key);

        return ['title' => filled($own['title'] ?? null) ? (string) $own['title'] : self::PAGES[$key], 'html' => $html];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->values;
    }

    /** Prompt AX: what an optional store account keeps, why, and how to delete it. */
    private function accountPrivacy(): string
    {
        $brand = e($this->brand());

        return '<h3>Akun pelanggan (tidak wajib)</h3>'
            .'<p>Belanja tidak memerlukan akun. Bila Anda memilih daftar, kami menyimpan: nomor WhatsApp (dipakai untuk masuk dengan kode sekali pakai), '
            .'nama, email bila diisi, alamat yang Anda simpan, dan persetujuan menerima promo beserta waktunya. Riwayat pesanan di akun dibaca dari catatan '
            .'pesanan dengan nomor yang sama.</p>'
            ."<p>Tujuannya: mengisi checkout otomatis, menampilkan status dan resi pesanan Anda, dan, hanya bila Anda setuju, mengirim info promo dari {$brand}. "
            .'Persetujuan promo bisa dicabut kapan saja di Akun saya. Kode masuk hanya disimpan dalam bentuk acak (hash) dan berlaku 5 menit.</p>'
            .'<p>Cara menghapus: buka Akun saya, pilih <strong>Hapus akun</strong>. Data akun, alamat tersimpan, dan semua perangkat yang masuk langsung dihapus. '
            .'Catatan pesanan yang sudah dibuat tetap disimpan penjual untuk memproses dan melayani pesanan itu.</p>'
            .'<p>Cookie: toko hanya memasang cookie akun saat Anda masuk, untuk menjaga Anda tetap masuk di toko ini. Cookie itu dihapus saat Anda keluar.</p>';
    }

    /** Prompt AY: while the affiliate programme is on, what it keeps (payout account), the 30-day link cookie, and leaving. */
    private function affiliatePrivacy(): string
    {
        if (AffiliateProgram::live() === null) {
            return '';
        }

        $brand = e($this->brand());
        $days = ProgramSettings::attributionDays();

        return '<h3>Program afiliasi</h3>'
            .'<p>Bila Anda bergabung sebagai afiliasi, kami menyimpan nomor WhatsApp akun Anda, nama panggilan, kanal utama, dan rekening bank atau e-wallet '
            ."untuk membayar komisi. Rekening disimpan terenkripsi dan hanya dilihat admin {$brand}. Peringkat hanya menampilkan nama panggilan dan jumlah paket. "
            .'Afiliasi tidak pernah melihat nama, nomor, atau alamat pembeli.</p>'
            ."<p>Cookie atribusi: saat Anda membuka tautan afiliasi, toko memasang cookie berisi kode acak selama {$days} hari agar pesanan Anda dihitung untuk "
            .'afiliasi yang membagikan tautan terakhir. Halaman lain tidak memasang cookie ini.</p>'
            .'<p>Afiliasi bisa berhenti kapan saja dari dasbor afiliasi; komisi yang sudah sah tetap dibayar. Syarat lengkap: <a href="/afiliasi/syarat">syarat program afiliasi</a>.</p>'
            .(AffiliateProgram::live()?->offer()->enabled
                ? '<p>Tawaran program afiliasi: beberapa hari setelah paket Anda diterima, kami dapat mengirim satu pesan WhatsApp berisi ajakan ikut program ini, '
                    .'hanya sekali per nomor. Pesan itu tidak memuat alamat, isi pesanan, atau data pembeli lain. Balas STOP agar kami tidak mengirim lagi; '
                    .'yang kami simpan hanya nomor dalam bentuk acak (hash), waktu, dan hasil pengiriman.</p>'
                : '');
    }

    private function builtIn(string $key): string
    {
        $brand = e($this->brand());

        return match ($key) {
            'tentang' => "<p>{$brand} menjual produk pilihan dengan pengiriman ke seluruh Indonesia.</p>",
            'kontak' => '<p>Hubungi kami lewat WhatsApp untuk pertanyaan seputar produk dan pesanan.</p>',
            'pengiriman' => '<p>Pesanan dikirim setelah pembayaran diterima (transfer) atau setelah pesanan COD dikonfirmasi lewat WhatsApp. Ongkir dihitung otomatis sesuai alamat dan kurir yang dipilih.</p>',
            'pengembalian' => '<p>Barang yang rusak atau tidak sesuai bisa dikembalikan. Hubungi kami lewat WhatsApp paling lambat 2 hari setelah barang diterima, dengan video pembukaan paket.</p>',
            'privasi' => "<p>{$brand} hanya memakai nama, nomor WhatsApp, dan alamat Anda untuk memproses dan mengirim pesanan, serta menghubungi Anda tentang pesanan itu. Data tidak dijual atau dibagikan selain kepada kurir.</p>"
                .'<p>Catatan pesanan (barang, alamat kirim, pembayaran, resi) disimpan penjual untuk memproses, mengirim, dan melayani pesanan itu, termasuk pengembalian.</p>'
                .$this->accountPrivacy().$this->affiliatePrivacy(),
            default => '',
        };
    }
}
