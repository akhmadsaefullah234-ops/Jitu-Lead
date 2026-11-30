<?php

namespace App\Shipping\Shipments;

use App\Ai\AdminFacts;
use App\Models\Lead;
use App\Models\Property;
use App\Models\User;

/**
 * The order of a lead whose resi is linked by hand while nothing about the order was recorded (Prompt AB, lead
 * #1251: no deal_value, shipping_cost or order_items). "Hubungkan resi" asks for the products, shipping and total,
 * starting from what CS agreed in the chat (App\Ai\AdminFacts), Everpro's order or the lead, and saves them on the lead
 * before the parcel is linked, so the one Purchase that follows carries the real value (total minus shipping).
 * Must run inside the tenant.
 */
final class LinkOrder
{
    /** The lead has no order on record: the form asks for it. */
    public static function needed(?Lead $lead): bool
    {
        return $lead !== null && (int) $lead->deal_value <= 0 && blank($lead->order_items);
    }

    /**
     * What the form starts with.
     *
     * @return array{items: list<array{product_id: ?int, variant: ?string, quantity: int}>, shipping_cost: ?int, order_total: ?int}
     */
    public static function suggest(Lead $lead, ?array $everpro = null): array
    {
        $agreed = AdminFacts::suggestion($lead) ?? [];

        return [
            'items' => [['product_id' => $lead->property_id, 'variant' => $lead->variant, 'quantity' => max(1, (int) ($lead->quantity ?: 1))]],
            'shipping_cost' => $agreed['ongkir'] ?? ($lead->shipping_cost !== null ? (int) $lead->shipping_cost : ($everpro['ongkir'] ?? null)),
            'order_total' => $agreed['total'] ?? ($everpro['total'] ?? null),
        ];
    }

    /**
     * Lines as order_items (product, name, variant, quantity, price). The products' worth is the total minus the
     * shipping, spread over the lines by their catalogue prices (evenly when no price is known).
     *
     * @param  list<array>  $lines
     * @return list<array{product_id: ?int, name: string, variant: ?string, quantity: int, price: int}>
     */
    public static function items(array $lines, int $shipping, int $total): array
    {
        $rows = [];

        foreach ($lines as $line) {
            $product = filled($line['product_id'] ?? null) ? Property::query()->find($line['product_id']) : null;

            if ($product === null) {
                continue;
            }

            $rows[] = ['product' => $product, 'variant' => filled($line['variant'] ?? null) ? trim((string) $line['variant']) : null, 'quantity' => max(1, (int) ($line['quantity'] ?? 1))];
        }

        $worth = max(0, $total - $shipping);
        $weights = array_map(fn (array $r) => max(0, (int) $r['product']->price_from) * $r['quantity'], $rows);
        $sum = array_sum($weights);
        $items = [];
        $left = $worth;

        foreach ($rows as $i => $row) {
            $share = $i === array_key_last($rows) ? $left
                : (int) round($worth * ($sum > 0 ? $weights[$i] / $sum : $row['quantity'] / max(1, array_sum(array_column($rows, 'quantity')))));
            $left -= $share;
            $items[] = ['product_id' => $row['product']->getKey(), 'name' => $row['product']->name, 'variant' => $row['variant'], 'quantity' => $row['quantity'],
                'price' => (int) round($share / $row['quantity'])];
        }

        return $items;
    }

    /**
     * Saves the order on the lead. Returns what was there before, to put back when linking fails.
     *
     * @return array<string, mixed>
     */
    public static function save(Lead $lead, array $lines, int $shipping, int $total, ?User $actor): array
    {
        $items = self::items($lines, $shipping, $total);

        if ($items === []) {
            throw new \InvalidArgumentException('Pilih produknya dulu.');
        }

        $before = $lead->only(['order_items', 'shipping_cost', 'shipping_cost_source', 'deal_value', 'property_id', 'variant', 'quantity']);
        $lead->forceFill([
            'order_items' => $items,
            'shipping_cost' => $shipping,
            'shipping_cost_source' => null,
            'deal_value' => $total,
            'property_id' => $lead->property_id ?? $items[0]['product_id'],
            'variant' => implode('; ', array_filter(array_map(fn (array $i) => count($items) > 1 ? trim($i['name'].' '.$i['variant']) : $i['variant'], $items))) ?: $lead->variant,
            'quantity' => array_sum(array_column($items, 'quantity')),
        ])->save();
        $rp = fn (int $v) => 'Rp'.number_format($v, 0, ',', '.');
        $lead->activities()->create(['user_id' => $actor?->getKey(), 'type' => 'note', 'meta' => ['order_items' => $items, 'ongkir' => $shipping, 'total' => $total, 'from' => 'link_resi'],
            'body' => 'Rincian pesanan diisi saat menghubungkan resi'.($actor ? ' oleh '.$actor->name : '').': '
                .implode(', ', array_map(fn (array $i) => trim($i['name'].' '.$i['variant']).' x'.$i['quantity'], $items)).'. Ongkir '.$rp($shipping).', total '.$rp($total).'.']);

        return $before;
    }

    /** Linking failed: the lead's order goes back to what it was, and its note goes. */
    public static function restore(Lead $lead, array $before): void
    {
        $lead->forceFill($before)->save();
        $lead->activities()->where('type', 'note')->where('meta->from', 'link_resi')->latest('id')->first()?->delete();
    }
}
