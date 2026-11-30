<?php

namespace App\Store;

use App\Models\ProductVariant;
use App\Models\Property;
use App\Shipping\ShippingQuote;

/**
 * The cart is kept in the buyer's browser; its prices never are. Every time the cart, the checkout summary or the
 * order itself is shown, its lines are priced here from the catalogue: only products shown on the store, a
 * variant that belongs to its product, the variant's own price else the product's, and the stock on hand.
 * Must run inside the tenant.
 */
final class Cart
{
    public const MAX_LINES = 30;

    public const MAX_QUANTITY = 99;

    /**
     * @param  mixed  $input  [{p: product id, v: variant id|null, q: quantity}]
     * @return array{lines: list<array<string, mixed>>, subtotal: int, count: int, errors: list<string>}
     */
    public static function price(mixed $input, int $low): array
    {
        $wanted = [];

        foreach (array_slice(is_array($input) ? array_values($input) : [], 0, self::MAX_LINES) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $product = filter_var($row['p'] ?? null, FILTER_VALIDATE_INT);
            $variant = isset($row['v']) && $row['v'] !== null && $row['v'] !== '' ? filter_var($row['v'], FILTER_VALIDATE_INT) : null;
            $quantity = filter_var($row['q'] ?? 1, FILTER_VALIDATE_INT);

            if ($product === false || $product <= 0 || $variant === false || $quantity === false || $quantity <= 0) {
                continue;
            }

            $key = $product.':'.($variant ?? '-');
            $wanted[$key] = ['p' => $product, 'v' => $variant, 'q' => min(self::MAX_QUANTITY, ($wanted[$key]['q'] ?? 0) + $quantity)];
        }

        $products = Catalog::query()->whereKey(array_unique(array_column($wanted, 'p')))->get()->keyBy('id');
        $lines = [];
        $errors = [];

        foreach ($wanted as $row) {
            /** @var Property|null $product */
            $product = $products[$row['p']] ?? null;

            if ($product === null) {
                $errors[] = 'Ada produk di keranjang yang sudah tidak dijual.';

                continue;
            }

            $variants = $product->variants;
            /** @var ProductVariant|null $variant */
            $variant = $row['v'] !== null ? $variants->firstWhere('id', $row['v']) : null;

            if ($variants->isNotEmpty() && $variant === null) {
                $errors[] = "Pilih varian {$product->name}.";

                continue;
            }

            if ($variants->isEmpty() && $row['v'] !== null) {
                $errors[] = "Varian {$product->name} sudah tidak tersedia.";

                continue;
            }

            $price = $variant?->effectivePrice($product) ?? (int) $product->price_from;
            $stock = $variant !== null ? $variant->stock : $product->stock;
            $label = trim($product->name.($variant ? ' '.$variant->name : ''));
            $error = null;

            if ($stock !== null && $stock < $row['q']) {
                $error = $stock <= 0 ? "Stok {$label} habis." : "Stok {$label} tinggal {$stock}.";
                $errors[] = $error;
            }

            $image = $product->images->first();
            $lines[] = [
                'product_id' => $product->getKey(),
                'variant_id' => $variant?->getKey(),
                'name' => $product->name,
                'variant' => $variant?->name,
                'slug' => $product->slug,
                'price' => $price,
                'compare' => ($c = $variant?->compare_price ?? $product->compare_price) !== null && (int) $c > $price ? (int) $c : null,
                'quantity' => $row['q'],
                'line_total' => $price * $row['q'],
                'stock' => $stock,
                'state' => Catalog::stockState($stock, $low),
                'image' => $image?->thumbUrl(),
                'error' => $error,
                'price_text' => ShippingQuote::rupiah($price),
                'line_total_text' => ShippingQuote::rupiah($price * $row['q']),
            ];
        }

        $subtotal = array_sum(array_column($lines, 'line_total'));

        return ['lines' => $lines, 'subtotal' => $subtotal, 'subtotal_text' => ShippingQuote::rupiah($subtotal),
            'count' => array_sum(array_column($lines, 'quantity')), 'errors' => array_values(array_unique($errors))];
    }

    /**
     * The lines as Shipping::quote and RecordOrder take them: the product by id, the variant by its name.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{product_id: int, varian: ?string, jumlah: int}>
     */
    public static function quoteItems(array $lines): array
    {
        return array_map(fn (array $l) => array_filter(['product_id' => $l['product_id'], 'varian' => $l['variant'], 'jumlah' => $l['quantity']], fn ($v) => $v !== null), $lines);
    }

    /** @return list<array{property_id: int, variant_id: ?int, quantity: int}> */
    public static function stockLines(array $lines): array
    {
        return array_map(fn (array $l) => ['property_id' => (int) $l['product_id'], 'variant_id' => $l['variant_id'] !== null ? (int) $l['variant_id'] : null, 'quantity' => (int) $l['quantity']], $lines);
    }
}
