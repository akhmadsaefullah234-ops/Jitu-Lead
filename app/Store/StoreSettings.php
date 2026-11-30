<?php

namespace App\Store;

use App\LandingPages\PageData;
use App\LandingPages\RichText;
use App\Models\Store;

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

        return ['title' => filled($own['title'] ?? null) ? (string) $own['title'] : self::PAGES[$key], 'html' => $html !== '' ? $html : $this->builtIn($key)];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->values;
    }

    private function builtIn(string $key): string
    {
        $brand = e($this->brand());

        return match ($key) {
            'tentang' => "<p>{$brand} menjual produk pilihan dengan pengiriman ke seluruh Indonesia.</p>",
            'kontak' => '<p>Hubungi kami lewat WhatsApp untuk pertanyaan seputar produk dan pesanan.</p>',
            'pengiriman' => '<p>Pesanan dikirim setelah pembayaran diterima (transfer) atau setelah pesanan COD dikonfirmasi lewat WhatsApp. Ongkir dihitung otomatis sesuai alamat dan kurir yang dipilih.</p>',
            'pengembalian' => '<p>Barang yang rusak atau tidak sesuai bisa dikembalikan. Hubungi kami lewat WhatsApp paling lambat 2 hari setelah barang diterima, dengan video pembukaan paket.</p>',
            'privasi' => "<p>{$brand} hanya memakai nama, nomor WhatsApp, dan alamat Anda untuk memproses dan mengirim pesanan, serta menghubungi Anda tentang pesanan itu. Data tidak dijual atau dibagikan selain kepada kurir.</p>",
            default => '',
        };
    }
}
