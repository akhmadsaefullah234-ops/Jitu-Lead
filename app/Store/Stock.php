<?php

namespace App\Store;

use App\Ai\ClosedOrder;
use App\Filament\Resources\Properties\PropertyResource;
use App\Models\Lead;
use App\Models\ProductVariant;
use App\Models\Property;
use App\Models\Shipment;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\Store;
use App\Models\StoreOrder;
use App\Models\User;
use App\Push\Alerts;
use App\Shipping\ShippingItem;
use App\Support\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Stock per variant (Prompt AA). A product or variant with a stock number is counted; one without (null) is
 * unlimited, the way every product behaved before.
 *
 * - An order takes its counted lines atomically: one conditional UPDATE per line (stock >= quantity), so two
 *   buyers of the last unit never both get it. A line that cannot be taken throws OutOfStock and the whole
 *   order rolls back. What was taken is kept as a reservation (App\Models\StockReservation).
 * - Orders from the store, the chat (App\Actions\RecordOrder) and order forms of the same product count against the
 *   same number. A chat order that only repeats what the lead already holds takes nothing again; a changed order
 *   (before it ships) gives the old lines back and takes the new ones.
 * - Batal gives the stock back when nothing has shipped. After a parcel left it waits: only CS marking the
 *   parcel received back ("Barang retur diterima") returns it.
 *
 * Must run inside the tenant.
 */
final class Stock
{
    /**
     * The counted lines of an order, merged: only products or variants that have a stock number.
     *
     * @param  list<array{property_id: int, variant_id: ?int, quantity: int}>  $lines
     * @return list<array{property_id: int, variant_id: ?int, quantity: int}>
     */
    public static function counted(array $lines): array
    {
        $merged = [];

        foreach ($lines as $line) {
            $product = (int) ($line['property_id'] ?? 0);
            $variant = isset($line['variant_id']) ? (int) $line['variant_id'] : null;
            $quantity = (int) ($line['quantity'] ?? 0);

            if ($product <= 0 || $quantity <= 0) {
                continue;
            }

            $tracked = $variant !== null
                ? ProductVariant::query()->whereKey($variant)->where('property_id', $product)->whereNotNull('stock')->exists()
                : Property::query()->whereKey($product)->whereNotNull('stock')->exists();

            if (! $tracked) {
                continue;
            }

            $key = $product.':'.($variant ?? '-');
            $merged[$key] = ['property_id' => $product, 'variant_id' => $variant, 'quantity' => ($merged[$key]['quantity'] ?? 0) + $quantity];
        }

        ksort($merged);

        return array_values($merged);
    }

    /**
     * The lines of a chat or form order (App\Shipping\ShippingItem): a variant is found by its name in the item's
     * variant text ("Hitam", "Hitam L"). A product with variants whose text names none of them is not counted (the
     * buyer did not say which); a product without variants counts against the product's own number.
     *
     * @param  list<ShippingItem>  $items
     * @return list<array{property_id: int, variant_id: ?int, quantity: int}>
     */
    public static function linesFromItems(array $items): array
    {
        $lines = [];

        foreach ($items as $item) {
            if ($item->product === null) {
                continue;
            }

            $variants = $item->product->variants()->where('active', true)->get();
            $variant = self::matchVariant($variants->all(), $item->variant);

            if ($variants->isNotEmpty() && $variant === null) {
                continue;
            }

            $lines[] = ['property_id' => (int) $item->product->getKey(), 'variant_id' => $variant?->getKey(), 'quantity' => $item->quantity];
        }

        return $lines;
    }

    /** @param  list<ProductVariant>  $variants */
    public static function matchVariant(array $variants, ?string $text): ?ProductVariant
    {
        $text = mb_strtolower(trim((string) $text));

        if ($text === '' || $variants === []) {
            return null;
        }

        foreach ($variants as $v) {
            if (mb_strtolower(trim($v->name)) === $text) {
                return $v;
            }
        }

        // The longest name written as a word of the text ("Hitam" in "warna hitam ukuran L"), so "Hitam Doff" beats "Hitam".
        usort($variants, fn (ProductVariant $a, ProductVariant $b) => mb_strlen($b->name) <=> mb_strlen($a->name));

        foreach ($variants as $v) {
            $name = mb_strtolower(trim($v->name));

            if ($name !== '' && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($name, '/').'(?![\p{L}\p{N}])/u', $text) === 1) {
                return $v;
            }
        }

        return null;
    }

    /**
     * Takes the counted lines of one order. Null when nothing in it is counted.
     *
     * @param  list<array{property_id: int, variant_id: ?int, quantity: int}>  $lines
     *
     * @throws OutOfStock
     */
    public function take(array $lines, ?Lead $lead, ?StoreOrder $order, string $source, ?User $user = null): ?StockReservation
    {
        $lines = self::counted($lines);

        if ($lines === []) {
            return null;
        }

        $crossed = [];

        $reservation = DB::transaction(function () use ($lines, $lead, $order, $source, $user, &$crossed) {
            $reservation = StockReservation::query()->create([
                'lead_id' => $lead?->getKey(), 'store_order_id' => $order?->getKey(), 'lines' => $lines, 'status' => StockReservation::HELD, 'source' => $source,
            ]);

            foreach ($lines as $line) {
                [$left, $label] = $this->decrement($line);
                $this->movement($line, -$line['quantity'], $left, 'order', $reservation, $user, $order ? 'Pesanan toko '.$order->number : ($lead ? 'Pesanan lead #'.$lead->getKey() : null));
                $crossed[] = [$line, $left + $line['quantity'], $left, $label];
            }

            return $reservation;
        });

        foreach ($crossed as [$line, $before, $after, $label]) {
            $this->changed($line, $before, $after, $label);
        }

        return $reservation;
    }

    /** Gives a reservation's lines back. Only a reservation that still holds stock (held or awaiting return). */
    public function release(StockReservation $reservation, string $why, string $status = StockReservation::RELEASED, ?User $user = null): bool
    {
        $changes = [];

        $done = DB::transaction(function () use ($reservation, $why, $status, $user, &$changes) {
            $fresh = StockReservation::query()->whereKey($reservation->getKey())->lockForUpdate()->first();

            if ($fresh === null || ! in_array($fresh->status, [StockReservation::HELD, StockReservation::AWAITING_RETURN, StockReservation::SHIPPED], true)) {
                return false;
            }

            foreach ((array) $fresh->lines as $line) {
                $table = $line['variant_id'] !== null ? 'product_variants' : 'properties';
                $id = $line['variant_id'] ?? $line['property_id'];
                $query = DB::table($table)->where('id', $id)->where('tenant_id', $fresh->tenant_id)->whereNotNull('stock');

                if ($query->clone()->increment('stock', (int) $line['quantity']) === 0) {
                    continue; // Set back to unlimited since: nothing to give back.
                }

                $left = (int) $query->clone()->value('stock');
                $this->movement($line, (int) $line['quantity'], $left, $status === StockReservation::RETURNED ? 'return' : 'release', $fresh, $user, $why);
                $changes[] = [$line, $left - (int) $line['quantity'], $left];
            }

            $fresh->forceFill(['status' => $status, 'settled_at' => now()])->save();
            $reservation->setRawAttributes($fresh->getAttributes(), true);

            return true;
        });

        foreach ($changes as [$line, $before, $after]) {
            $this->changed($line, $before, $after, null);
        }

        return $done;
    }

    /**
     * A chat, form or agent order recorded on a lead (App\Actions\RecordOrder): its lines count against the stock.
     * Called inside RecordOrder's transaction, before the stage moves, so an OutOfStock rolls the order back.
     *
     * @param  list<ShippingItem>  $items
     *
     * @throws OutOfStock
     */
    public function forLeadOrder(Lead $lead, array $items, ?User $user = null): void
    {
        $lines = self::counted(self::linesFromItems($items));
        $held = StockReservation::query()->where('lead_id', $lead->getKey())->where('status', StockReservation::HELD)->with('storeOrder')->get();

        // The lead's earlier order already left (a parcel, the shipping stage): what it holds stays taken.
        if (ClosedOrder::closed($lead)) {
            foreach ($held as $r) {
                if ($r->storeOrder?->status !== StoreOrder::REVIEW) {
                    $r->forceFill(['status' => StockReservation::SHIPPED, 'settled_at' => now()])->save();
                }
            }
            $held = collect();
        }

        // A store order CS still has to look at is its own order: never replaced by this one.
        $replaceable = $held->filter(fn (StockReservation $r) => $r->storeOrder?->status !== StoreOrder::REVIEW);

        if ($replaceable->contains(fn (StockReservation $r) => (array) $r->lines == $lines)) {
            return; // The same order again (the buyer's OK to a store COD order, a confirmation repeated): nothing more taken.
        }

        foreach ($replaceable as $r) {
            $this->release($r, 'pesanan diubah sebelum dikirim', user: $user);
        }

        $this->take($lines, $lead, null, 'chat', $user);
    }

    /**
     * The lead moved to Batal. Nothing shipped: every reservation it holds goes back now. A parcel is on its way
     * (active shipment): they wait for "Barang retur diterima".
     */
    public function cancelled(Lead $lead, ?User $user = null): void
    {
        $shipped = Shipment::latestFor($lead) !== null;

        foreach (StockReservation::query()->where('lead_id', $lead->getKey())->whereIn('status', [StockReservation::HELD, StockReservation::SHIPPED])->get() as $r) {
            if ($shipped || $r->status === StockReservation::SHIPPED) {
                $r->forceFill(['status' => StockReservation::AWAITING_RETURN])->save();
            } else {
                $this->release($r, 'pesanan batal', user: $user);
            }
        }

        StoreOrder::query()->where('lead_id', $lead->getKey())->whereIn('status', [StoreOrder::RECORDED, StoreOrder::COD_CHECK])
            ->update(['status' => StoreOrder::CANCELLED]);
    }

    /** CS marked the returned parcel received back: the stock of the lead's cancelled or shipped order comes back. */
    public function returnReceived(Lead $lead, ?User $user = null): int
    {
        $count = 0;

        foreach (StockReservation::query()->where('lead_id', $lead->getKey())->whereIn('status', [StockReservation::AWAITING_RETURN, StockReservation::SHIPPED, StockReservation::HELD])->get() as $r) {
            $count += $this->release($r, 'barang retur diterima kembali', StockReservation::RETURNED, $user) ? 1 : 0;
        }

        if ($count > 0) {
            $lead->activities()->create(['user_id' => $user?->getKey(), 'type' => 'note', 'body' => 'Barang retur diterima kembali; stok dikembalikan.']);
        }

        return $count;
    }

    /** What the store shows for an amount on hand: null (unlimited), 0 (sold out), or the count. */
    public static function threshold(): int
    {
        return Store::current()?->settings()->lowStock() ?? StoreSettings::DEFAULT_LOW_STOCK;
    }

    /** @return array{0: int, 1: string} the count left and the line's name */
    private function decrement(array $line): array
    {
        $tenant = app(CurrentTenant::class)->id();

        if ($line['variant_id'] !== null) {
            $query = DB::table('product_variants')->where('id', $line['variant_id'])->where('property_id', $line['property_id'])->where('tenant_id', $tenant);
            $label = trim(Property::query()->whereKey($line['property_id'])->value('name').' '.$query->clone()->value('name'));
        } else {
            $query = DB::table('properties')->where('id', $line['property_id'])->where('tenant_id', $tenant);
            $label = (string) Property::query()->whereKey($line['property_id'])->value('name');
        }

        // One statement: Postgres checks stock >= quantity again on the locked row, so the last unit goes to one order only.
        $taken = $query->clone()->whereNotNull('stock')->where('stock', '>=', $line['quantity'])->decrement('stock', $line['quantity']);

        if ($taken === 0) {
            throw new OutOfStock($label, max(0, (int) $query->clone()->value('stock')));
        }

        return [(int) $query->clone()->value('stock'), $label];
    }

    private function movement(array $line, int $change, int $after, string $reason, ?StockReservation $r, ?User $user, ?string $note): void
    {
        StockMovement::query()->create([
            'property_id' => $line['property_id'], 'product_variant_id' => $line['variant_id'], 'stock_reservation_id' => $r?->getKey(),
            'change' => $change, 'stock_after' => $after, 'reason' => $reason, 'user_id' => $user?->getKey(), 'note' => $note ? mb_substr($note, 0, 255) : null,
        ]);
    }

    /**
     * After a count changed: store pages are refreshed when what they show changes (sold out, low, back in stock),
     * and the admins are told once when it reaches the low mark or runs out.
     */
    private function changed(array $line, int $before, int $after, ?string $label): void
    {
        $low = self::threshold();
        $state = fn (int $n) => $n <= 0 ? 'out' : ($n <= $low ? 'low' : 'ok');

        if ($state($before) !== $state($after) || $state($after) === 'low') {
            PageCache::bump(app(CurrentTenant::class)->id());
        }

        if ($after < $before && $state($after) !== 'ok' && ($state($before) === 'ok' || $after <= 0)) {
            try {
                $label ??= (string) Property::query()->whereKey($line['property_id'])->value('name');
                app(Alerts::class)->lowStock($label, $after, PropertyResource::getUrl('edit', ['record' => $line['property_id']], tenant: app(CurrentTenant::class)->get()));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
