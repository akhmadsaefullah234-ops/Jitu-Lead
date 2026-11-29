<?php

namespace App\Ai;

use App\Automation\RetailStages;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Shipment;
use App\Shipping\ShippingItem;
use App\Shipping\ShippingQuote;
use Carbon\CarbonInterface;

/**
 * A shop order that is already closed (Prompt S, 29-11-2026): the AI never sends it a COD check, never records it
 * again and never moves it, with the COD check on or off. An order is closed when the lead has an active parcel
 * (booked here or a tracking number linked by hand, not cancelled or failed), or the lead is in "Dikemas & dikirim"
 * or after it ("Selesai"), however it got there. An order_recorded with the same content (products, variants,
 * quantities, address, courier, way of paying) is never written twice either.
 *
 * What a recorded order holds is kept on its activity (meta isi, from this change on); older activities are read
 * from the lead itself. Must run inside the tenant.
 */
final class ClosedOrder
{
    /** catat_pesanan result: the same order is already recorded or closed, nothing happens. */
    public const SAME = 'sudah_tercatat';

    /** catat_pesanan result: a closed order the buyer wants changed or cancelled: CS takes it. */
    public const CHANGE = 'perlu_cs';

    public const SAME_RESULT = 'Pesanan pembeli ini SUDAH TERCATAT dan sedang diproses; tidak ada yang dicatat ulang dan tidak ada konfirmasi baru. '
        .'Jangan merangkum ulang pesanan, jangan menyebut ulang total, dan jangan meminta OK/SESUAI. Jawab biasa dan singkat, mis. pesanannya sudah tercatat dan sedang diproses.';

    public const CHANGE_RESULT = 'Pesanan pembeli ini SUDAH CLOSING (resi sudah dibuat atau pesanan sudah di tahap kirim). Perubahan atau pembatalan tidak dicatat AI; '
        .'CS yang menangani. Jangan menjanjikan perubahan.';

    /** Told to the model while the lead's order is closed. */
    public const NOTE = 'PESANAN SUDAH CLOSING: pesanan pembeli ini sudah tercatat dan sedang diproses (%s). Jangan merangkum ulang pesanan, jangan menyebut ulang total, '
        .'dan jangan meminta konfirmasi atau OK/SESUAI lagi. Balasan seperti "siap", "ok", "terima kasih", "ditunggu" dijawab singkat seperti ucapan biasa. '
        .'Bila pembeli meminta perubahan pesanan (alamat, warna, ukuran, jumlah, cara bayar) atau pembatalan, panggil '.ReplySignals::HANDOFF_TOOL.'; jangan mengubah pesanan sendiri. '
        .'Panggil '.ShopTools::RECORD.' hanya bila pembeli jelas memesan lagi (format order baru, tambahan unit di luar pesanan ini, atau memesan lagi setelah pesanan selesai), dengan pesanan_baru true.';

    /** Why the lead's order counts as closed (for the model and the logs), or null when it is not. */
    public static function reason(?Lead $lead): ?string
    {
        if ($lead === null || $lead->getKey() === null) {
            return null;
        }

        if (($parcel = Shipment::latestFor($lead)) !== null) {
            return filled($parcel->awb) ? 'resi '.$parcel->courier.' '.$parcel->awb : 'resi sedang dibuat';
        }

        $lead->loadMissing('stage');

        return in_array(self::stageKey($lead), [RetailStages::SHIPPING, RetailStages::DONE], true) ? 'tahap '.$lead->stage->name : null;
    }

    /**
     * When the order last became closed: the active parcel was booked or linked, or the lead entered the shipping
     * stage or a later one. Null when it is not closed.
     */
    public static function closedAt(?Lead $lead): ?CarbonInterface
    {
        if (self::reason($lead) === null) {
            return null;
        }

        $times = array_filter([
            Shipment::latestFor($lead)?->created_at,
            in_array(self::stageKey($lead), [RetailStages::SHIPPING, RetailStages::DONE], true) ? $lead->stage_entered_at : null,
        ]);

        return $times === [] ? null : max($times);
    }

    /** A new order drafted after the lead's order closed and after its last recorded order (the buyer ordering again). */
    public static function newOrderStarted(Lead $lead): bool
    {
        $activities = LeadActivity::query()->where('lead_id', $lead->getKey());
        $since = array_filter([self::closedAt($lead), (clone $activities)->where('type', 'order_recorded')->latest('id')->first()?->created_at]);

        return $since !== [] && (clone $activities)->where('type', 'order_draft')->where('created_at', '>', max($since))->exists();
    }

    public static function closed(?Lead $lead): bool
    {
        return self::reason($lead) !== null;
    }

    /**
     * What an order asks for, compared with what is recorded:
     * - null: write it (nothing closed, a changed order before any parcel or shipping stage, or a new order);
     * - SAME: the same order is recorded already, or the lead is closed and the buyer only acknowledges;
     * - CHANGE: the lead is closed and the order differs (a change or a cancellation), or a "new" order that is
     *   word for word the one already on its way: CS decides.
     *
     * @param  array{items: list<array>, alamat: string, kurir: ?string, bayar: ?string}  $isi  see content()
     */
    public static function verdict(Lead $lead, array $isi, bool $newOrder = false, bool $ack = false): ?string
    {
        $key = self::stageKey($lead);
        // The previous order ended ("Selesai" or "Batal"): the buyer may order again, the same thing too.
        $ended = in_array($key, [RetailStages::DONE, RetailStages::CANCELLED], true);
        $closed = self::closed($lead);

        if ($newOrder && $ended) {
            return null;
        }

        $recorded = self::recorded($lead);
        $same = $recorded !== null && $key !== RetailStages::CANCELLED && self::same($recorded, $isi);

        if ($same) {
            return $newOrder && $closed ? self::CHANGE : self::SAME;
        }

        if (! $closed || $newOrder) {
            return null;
        }

        // Closed by hand (CS moved the lead, linked a parcel) with no order recorded: the order is what the lead holds.
        $held = $recorded ?? self::leadOrder($lead, false);

        return $ack || $held === null || self::same($held, $isi) ? self::SAME : self::CHANGE;
    }

    /**
     * The content of an order as it is compared: items (product or name, variant, quantity), address words,
     * courier and way of paying.
     *
     * @param  list<ShippingItem|array>  $items
     * @return array{items: list<array>, alamat: string, kurir: ?string, bayar: ?string}
     */
    public static function content(array $items, string $address, ?string $courier, ?string $payment): array
    {
        $lines = array_map(function ($item) {
            $data = $item instanceof ShippingItem ? $item->toData() : (array) $item;
            $product = $data['product_id'] ?? null;

            return [$product !== null ? (int) $product : self::words((string) ($data['name'] ?? '')), self::words((string) ($data['variant'] ?? '')), (int) ($data['quantity'] ?? 0)];
        }, $items);
        sort($lines);

        return ['items' => $lines, 'alamat' => self::words($address), 'kurir' => filled($courier) ? self::words((string) $courier) : null,
            'bayar' => filled($payment) ? mb_strtolower((string) $payment) : null];
    }

    /** The shipping address as RecordOrder writes it: what the buyer wrote, then kecamatan, city and province unless already there. */
    public static function address(string $address, ?string $kecamatan, ShippingQuote $quote): string
    {
        $address = trim($address);

        return implode(', ', [$address, ...array_filter([$kecamatan, $quote->city, $quote->province], fn ($p) => filled($p) && ! str_contains(mb_strtolower($address), mb_strtolower((string) $p)))]);
    }

    /** The order last recorded on the lead: its content, else (activities from before this change) the lead's own order data. Null: none recorded. */
    public static function recorded(Lead $lead): ?array
    {
        $last = LeadActivity::query()->where('lead_id', $lead->getKey())->where('type', 'order_recorded')->latest('id')->first();

        if ($last === null) {
            return null;
        }

        return is_array($last->meta['isi'] ?? null) ? $last->meta['isi'] : self::leadOrder($lead, true);
    }

    /** The order data on the lead; courier and way of paying only when an order was recorded (else they may be guesses). */
    private static function leadOrder(Lead $lead, bool $recorded): ?array
    {
        if (blank($lead->order_items) || blank($lead->shipping_address)) {
            return null;
        }

        return self::content((array) $lead->order_items, (string) $lead->shipping_address, $recorded ? $lead->courier : null, $recorded ? $lead->payment_type : null);
    }

    /** The new order $b is the recorded order $a: items and address agree; courier and way of paying only when both sides know them. */
    public static function same(array $a, array $b): bool
    {
        if (($a['items'] ?? null) != ($b['items'] ?? null) || ! self::sameAddress((string) ($a['alamat'] ?? ''), (string) ($b['alamat'] ?? ''))) {
            return false;
        }

        foreach (['kurir', 'bayar'] as $field) {
            if (filled($a[$field] ?? null) && filled($b[$field] ?? null) && $a[$field] !== $b[$field]) {
                return false;
            }
        }

        return true;
    }

    /**
     * The order a Purchase stands for (App\Tracking\PipelineConversions::eventId): the newest order or digital
     * purchase, but an order_recorded that only repeats the one before it (same content, no "Selesai"/"Batal" in
     * between, as before this change) stands for that earlier one, so it never counts as a second purchase.
     */
    public static function purchaseOrderId(Lead $lead): ?int
    {
        $rows = LeadActivity::query()->where('lead_id', $lead->getKey())->whereIn('type', ['order_recorded', 'purchase_recorded', 'stage_changed'])
            ->orderByDesc('id')->limit(200)->get(['id', 'type', 'body', 'meta']);
        $pick = null;
        $ended = null;

        foreach ($rows as $row) {
            if ($row->type === 'stage_changed') {
                if ($pick !== null) {
                    $ended ??= self::endedStageIds();

                    if (in_array((int) ($row->meta['to'] ?? 0), $ended, true)) {
                        break;
                    }
                }

                continue;
            }

            if ($pick === null) {
                $pick = $row;

                if ($row->type !== 'order_recorded') {
                    break;
                }

                continue;
            }

            if ($row->type !== 'order_recorded' || ! self::repeats($pick, $row)) {
                break;
            }

            $pick = $row;
        }

        return $pick?->getKey();
    }

    /** Two order_recorded activities of the same order: their content, else (older ones) their text after "dicatat oleh …:". */
    private static function repeats(LeadActivity $later, LeadActivity $earlier): bool
    {
        if (is_array($later->meta['isi'] ?? null) && is_array($earlier->meta['isi'] ?? null)) {
            return self::same($earlier->meta['isi'], $later->meta['isi']);
        }

        $text = fn (LeadActivity $a) => trim(preg_replace('/^[^:]*:/u', '', (string) $a->body, 1));

        return $text($later) !== '' && $text($later) === $text($earlier);
    }

    /** @return list<int> */
    private static function endedStageIds(): array
    {
        $stages = new RetailStages;

        return array_values(array_filter([$stages->stage(RetailStages::DONE)?->getKey(), $stages->stage(RetailStages::CANCELLED)?->getKey()]));
    }

    private static function stageKey(Lead $lead): ?string
    {
        $lead->loadMissing('stage');

        return (new RetailStages)->keyOf($lead->stage);
    }

    /** Words of an address that say nothing on their own ("Kel.", "Jl.", "RT"); their names and numbers stay. */
    private const ADDRESS_FILLERS = ['jl', 'jln', 'jalan', 'no', 'nomor', 'rt', 'rw', 'kel', 'kelurahan', 'desa', 'ds', 'kec', 'kecamatan', 'kota', 'kab', 'kabupaten',
        'prov', 'provinsi', 'gg', 'gang', 'dusun', 'dsn', 'kode', 'pos'];

    /**
     * The new address says nothing the recorded one does not: every word of it (in any order, without fillers) is
     * in the recorded address, which the system wrote out with kecamatan, city, province and postal code. A new
     * street, number, RT/RW or place is a change.
     */
    private static function sameAddress(string $recorded, string $new): bool
    {
        $words = fn (string $s) => array_diff(array_unique(array_filter(explode(' ', $s), fn ($w) => $w !== '')), self::ADDRESS_FILLERS);
        $new = $words($new);

        return $new !== [] && array_diff($new, $words($recorded)) === [];
    }

    private static function words(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text))));
    }
}
