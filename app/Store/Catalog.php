<?php

namespace App\Store;

use App\Models\ProductVariant;
use App\Models\Property;
use App\Shipping\ShippingPromos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What the store shows: products the agency marked "Tampilkan di toko" (Produk > Toko online), their categories
 * (the product's Kategori), photos, variants, prices and stock. Must run inside the tenant.
 */
final class Catalog
{
    public const PER_PAGE = 24;

    public static function query(): Builder
    {
        return Property::query()->where('store_visible', true)->whereNotNull('slug')->whereNotNull('price_from')
            ->with(['images', 'variants' => fn ($q) => $q->where('active', true)]);
    }

    /** @return Collection<int, array{name: string, slug: string, count: int}> */
    public static function categories(): Collection
    {
        return Property::query()->where('store_visible', true)->whereNotNull('slug')->whereNotNull('price_from')->whereNotNull('property_type')
            ->get(['property_type'])->groupBy(fn (Property $p) => trim((string) $p->property_type))
            ->filter(fn ($group, $name) => $name !== '' && Str::slug($name) !== '')
            ->map(fn ($group, $name) => ['name' => $name, 'slug' => Str::slug($name), 'count' => $group->count()])
            ->sortBy('name')->values();
    }

    public static function categoryBySlug(string $slug): ?array
    {
        return self::categories()->firstWhere('slug', $slug);
    }

    /** sold out, low (with the count), in stock, or unlimited (null) */
    public static function stockState(?int $stock, int $low): string
    {
        return match (true) {
            $stock === null => 'unlimited',
            $stock <= 0 => 'out',
            $stock <= $low => 'low',
            default => 'ok',
        };
    }

    /**
     * A product as its card and page show it.
     *
     * @return array<string, mixed>
     */
    public static function card(Property $product, int $low): array
    {
        $variants = $product->variants->map(fn (ProductVariant $v) => [
            'id' => $v->getKey(),
            'name' => $v->name,
            'price' => $v->effectivePrice($product),
            'compare' => self::compare($v->compare_price ?? $product->compare_price, $v->effectivePrice($product)),
            'stock' => $v->stock,
            'state' => self::stockState($v->stock, $low),
        ])->values()->all();

        $prices = $variants === [] ? [(int) $product->price_from] : array_values(array_filter(array_column($variants, 'price'), fn ($p) => $p !== null));
        $min = $prices === [] ? (int) $product->price_from : min($prices);
        $max = $prices === [] ? $min : max($prices);
        $state = $variants === [] ? self::stockState($product->stock, $low)
            : (collect($variants)->every(fn ($v) => $v['state'] === 'out') ? 'out' : (collect($variants)->contains(fn ($v) => in_array($v['state'], ['ok', 'unlimited'], true)) ? 'ok' : 'low'));

        return [
            'id' => $product->getKey(),
            'name' => $product->name,
            'slug' => $product->slug,
            'category' => filled($product->property_type) ? trim((string) $product->property_type) : null,
            'category_slug' => filled($product->property_type) ? Str::slug((string) $product->property_type) : null,
            'price' => $min,
            'price_max' => $max,
            'compare' => self::compare($product->compare_price, $min),
            'promo' => $product->promo_text,
            'description' => $product->store_description,
            'details' => (array) $product->details,
            'images' => $product->images->map(fn ($i) => ['url' => $i->url(), 'thumb' => $i->thumbUrl(), 'alt' => $i->alt ?: $product->name])->values()->all(),
            'variants' => $variants,
            'stock' => $variants === [] ? $product->stock : null,
            'state' => $state,
            'ship_badge' => self::shipBadge($product),
            'ship_promos' => array_map(fn (array $rule) => $rule['label'] ?: ShippingPromos::describe($rule, (string) $product->name), ShippingPromos::rules($product->shipping_promos)),
        ];
    }

    /**
     * The short shipping mark of a card (Prompt AW), only from the product's own promo rules (Produk > Iklan &
     * promo): "Gratis ongkir" with its area and minimum when it has one, else "Promo ongkir". Null without a rule.
     */
    public static function shipBadge(Property $product): ?string
    {
        $rules = ShippingPromos::rules($product->shipping_promos);

        if ($rules === []) {
            return null;
        }

        $free = collect($rules)->filter(fn ($r) => $r['type'] === 'free' || ($r['type'] === 'cap' && $r['amount'] === 0))
            ->sortBy(fn ($r) => [$r['area'] === 'all' ? 0 : 1, $r['min_quantity']])->first();

        if ($free === null) {
            return 'Promo ongkir';
        }

        $where = match ($free['area']) {
            'all' => '', 'java_bali' => ' Jawa-Bali', 'outside_java_bali' => ' luar Jawa-Bali', default => ' wilayah tertentu',
        };

        return 'Gratis ongkir'.$where.($free['min_quantity'] > 1 ? ' min. '.$free['min_quantity'] : '');
    }

    private static function compare(mixed $compare, ?int $price): ?int
    {
        return $compare !== null && $price !== null && (int) $compare > $price ? (int) $compare : null;
    }
}
