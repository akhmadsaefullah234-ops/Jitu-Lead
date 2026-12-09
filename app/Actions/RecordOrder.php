<?php

namespace App\Actions;

use App\Ai\ClosedOrder;
use App\Ai\LeadQuote;
use App\Automation\StageAutomation;
use App\Leads\ChatShippingDetails;
use App\Models\Lead;
use App\Models\Stage;
use App\Models\StoreOrder;
use App\Models\User;
use App\Payments\PaymentInstructions;
use App\Shipping\Shipping;
use App\Shipping\ShippingItem;
use App\Shipping\ShippingOption;
use App\Shipping\ShippingQuote;
use App\Shipping\ShippingSettings;
use App\Store\OutOfStock;
use App\Store\Stock;
use Illuminate\Support\Facades\DB;

/**
 * Writes a shop order onto its lead: items, variant, quantity, shipping address, courier, the shipping cost and
 * the total. A confirmed order moves the lead to "Menunggu pembayaran" (transfer) or "Dikemas & dikirim" (cash
 * on delivery); a draft (details complete, buyer not confirmed yet) moves it to "Order masuk". For shops those
 * moves follow Pengaturan > Otomatisasi tahap (App\Automation\StageAutomation). The shipping cost is always
 * priced again here, so no caller (the AI included) can set it.
 */
class RecordOrder
{
    public const PAYMENT_STAGE = 'Menunggu pembayaran';

    public const DRAFT = 'draft';

    public const PAYMENTS = ['transfer', 'cod'];

    /** catat_pesanan result: a counted stock cannot cover the order (App\Store\Stock). */
    public const OUT_OF_STOCK = 'stok_habis';

    public function __construct(private MoveLeadToStage $move, private StageAutomation $automation) {}

    /**
     * @param  array{items?: list<array>, alamat?: ?string, kecamatan?: ?string, kota?: ?string, provinsi?: ?string, kurir?: ?string, status?: ?string, nama?: ?string, pembayaran?: ?string}  $order
     * @param  array{total: int, ongkir: int}|null  $admin  the total and shipping an admin wrote in the chat and the buyer agreed to
     *                                                      (App\Ai\AdminAmounts): written as they are, never priced again, and the
     *                                                      order is recorded even where the shipping cannot be priced
     * @return array{status: string, pesan: string, ongkir?: int, total?: ?int, tahap?: ?string}
     */
    public function __invoke(Lead $lead, array $order, User $actor, string $by = 'agen', ?array $admin = null): array
    {
        // No courier named: the shop's primary courier. A courier it does not use asks for an admin.
        $courier = filled($order['kurir'] ?? null) ? trim((string) $order['kurir']) : null;
        $place = LeadQuote::exactPlace($lead, $order['kota'] ?? null);
        $quote = Shipping::quote($lead->tenant, $order['kota'] ?? null, $order['provinsi'] ?? null, $order['items'] ?? [], $order['kecamatan'] ?? null,
            $courier, $order['kode_pos'] ?? $place['kode_pos'] ?? null, $order['kelurahan'] ?? $place['kelurahan'] ?? null, $lead);

        if ($admin !== null && ($order['status'] ?? null) !== self::DRAFT) {
            $quote = self::adminQuote($lead, $order, $quote, $courier, (int) $admin['ongkir']);

            if ($quote === null) {
                return ['status' => 'produk_belum_jelas', 'pesan' => 'Produk pesanan tidak dikenali.'];
            }
        }

        if (! $quote->ok()) {
            return ['status' => $quote->status, 'pesan' => $quote->message];
        }

        if (($order['status'] ?? null) === self::DRAFT) {
            return $this->draft($lead, $order, $quote, $actor, $by);
        }

        // What the buyer said now, else what the order form already recorded ("other": QRIS, e-wallet), else transfer.
        $payment = in_array($order['pembayaran'] ?? null, self::PAYMENTS, true) ? $order['pembayaran']
            : (in_array($lead->payment_type, [...self::PAYMENTS, 'other'], true) ? $lead->payment_type : 'transfer');

        $option = $courier === null ? ($quote->options[0] ?? null) : $quote->option($courier);
        $address = trim((string) ($order['alamat'] ?? ''));

        if ($option === null) {
            return ['status' => 'kurir_belum_dipilih', 'pesan' => 'Kurir belum dipilih. Pilihan: '.implode(', ', array_map(fn ($o) => $o->courier, $quote->options)).'.'];
        }

        if ($address === '') {
            return ['status' => 'alamat_belum_lengkap', 'pesan' => 'Alamat kirim lengkap belum diketahui.'];
        }

        $subtotal = $quote->subtotal();
        // Prompt AY: a store order through an affiliate link carries the buyer's discount, read from that store order of
        // this lead (never from the input, which the AI's tool call also fills).
        $discount = $admin === null ? self::affiliateDiscount($lead, $order) : 0;
        $order['potongan'] = $discount;
        $total = $admin !== null ? (int) $admin['total'] : ($subtotal !== null ? max(0, $subtotal + $option->price - $discount) : null);
        // The city and province are added unless the buyer already wrote them
        $fullAddress = ClosedOrder::address($address, $order['kecamatan'] ?? null, $quote);

        // An order already closed (a parcel, the shipping stage) or recorded with the same content is never written
        // again: no second activity, no stage move, no payment instruction, no second Purchase (App\Ai\ClosedOrder).
        $isi = ClosedOrder::content($quote->items, $fullAddress, $option->courier, $payment);

        if (($refused = self::refused($lead, $isi, $order)) !== null) {
            return $refused;
        }

        try {
            $stage = $this->write($lead, $quote, $option, $fullAddress, $total, $actor, $by, $order, $payment, $isi, $admin !== null);
        } catch (OutOfStock $e) {
            // Stock per variant (Prompt AA): nothing was written; the buyer is offered another variant or CS takes it.
            return ['status' => self::OUT_OF_STOCK, 'pesan' => $e->getMessage().' Pesanan belum dicatat. Tawarkan varian lain atau jumlah yang tersedia; jangan menjanjikan stok.'];
        }

        return $this->after($lead, $quote, $option, $subtotal, $total, $payment, $actor, $stage);
    }

    /** @throws OutOfStock */
    private function write(Lead $lead, ShippingQuote $quote, $option, string $fullAddress, ?int $total, User $actor, string $by, array $order, string $payment, array $isi, bool $admin = false): ?string
    {
        return DB::transaction(function () use ($lead, $quote, $option, $fullAddress, $total, $actor, $by, $order, $payment, $isi, $admin) {
            $first = $quote->items[0];

            // The order's counted stock (App\Store\Stock), before anything is written. A store order took its stock
            // at checkout already (toko = its id).
            if (! isset($order['toko'])) {
                app(Stock::class)->forLeadOrder($lead, $quote->items, $by === 'AI' ? null : $actor);
            }

            $lead->paymentFromChat = true;
            $lead->fill(array_filter(['name' => filled($order['nama'] ?? null) ? trim($order['nama']) : null]) + [
                'payment_type' => $payment,
                // Chosen in the chat when the buyer confirmed the order, else assumed: confirmed only when said.
                'payment_type_source' => in_array($order['pembayaran'] ?? null, self::PAYMENTS, true) ? null : ($lead->payment_type === $payment ? $lead->payment_type_source : 'chat'),
                'shipping_province' => $quote->province,
                'property_id' => $first->product?->getKey() ?? $lead->property_id,
                'variant' => implode('; ', array_filter(array_map(fn (ShippingItem $i) => count($quote->items) > 1 ? trim($i->name.' '.$i->variant) : $i->variant, $quote->items))) ?: null,
                'quantity' => array_sum(array_map(fn (ShippingItem $i) => $i->quantity, $quote->items)),
                'shipping_address' => $fullAddress,
                'courier' => $option->courier,
                'shipping_cost' => $option->price,
                // A cost CS typed stays marked as typed (null), so it is never priced over.
                'shipping_cost_source' => $quote->source === ShippingSettings::MANUAL ? null : $quote->source,
                'order_items' => array_map(fn (ShippingItem $i) => $i->toArray(), $quote->items),
                'deal_value' => $total ?? $lead->deal_value,
            ]);
            $lead->save();

            $lead->activities()->create([
                'user_id' => $by === 'AI' ? null : $actor->getKey(),
                'type' => 'order_recorded',
                'body' => "Pesanan dicatat oleh {$by}: ".implode(', ', array_map(fn (ShippingItem $i) => trim($i->name.' '.$i->variant).' x'.$i->quantity, $quote->items))
                    .". Ongkir {$option->courier} ".ShippingQuote::rupiah($option->price)
                    .($option->discount() > 0 ? ' (normal '.ShippingQuote::rupiah($option->normalPrice).', '.$option->promo.')' : '')
                    .((int) ($order['potongan'] ?? 0) > 0 && ! $admin ? ', potongan afiliasi '.ShippingQuote::rupiah((int) $order['potongan']) : '').($total !== null ? ', total '.ShippingQuote::rupiah($total) : '')
                    .match ($payment) {
                        'cod' => '. Bayar di tempat (COD)', 'other' => '. Bayar lainnya (QRIS/e-wallet)', default => '. Bayar transfer'
                    }
                    // A shop that prices with Everpro sees where this price came from (the zone table when Everpro could not answer).
                    .($admin ? '. Ongkir dan total dari rincian admin di chat'
                        : (ShippingSettings::of($lead->tenant)->provider() === ShippingSettings::EVERPRO || $quote->source === ShippingSettings::EVERPRO ? '. Ongkir dari '.$quote->sourceLabel() : '')),
                'meta' => ['ongkir' => $option->price, 'ongkir_normal' => $option->discount() > 0 ? $option->normalPrice : null, 'promo_ongkir' => $option->promo, 'total' => $total,
                    'berat_kg' => $quote->billableKg, 'zona' => $quote->zone, 'pembayaran' => $payment, 'sumber_ongkir' => $quote->source, 'catatan_sumber_ongkir' => $quote->sourceNote,
                    'isi' => $isi] + (($order['pesanan_baru'] ?? false) === true ? ['pesanan_baru' => true] : []) + (isset($order['toko']) ? ['toko' => $order['toko']] : [])
                    + ($admin ? ['rincian_admin' => true] : []) + ((int) ($order['potongan'] ?? 0) > 0 && ! $admin ? ['potongan_afiliasi' => (int) $order['potongan']] : []),
            ]);

            return $this->automation->applies() ? $this->automation->orderConfirmed($lead, $payment) : $this->moveToPayment($lead, $actor);
        });
    }

    private static function affiliateDiscount(Lead $lead, array $order): int
    {
        if (! isset($order['toko']) || ! is_numeric($order['toko'])) {
            return 0;
        }

        return max(0, (int) StoreOrder::query()->whereKey((int) $order['toko'])->where('lead_id', $lead->getKey())->value('affiliate_discount'));
    }

    private function after(Lead $lead, ShippingQuote $quote, $option, ?int $subtotal, ?int $total, string $payment, User $actor, ?string $stage): array
    {
        $this->structure($lead);

        // Tenant yang mengisi rekening (Pengaturan > Pembayaran): instruksi bayar disusun dan dikirim sistem dari total ini.
        // Tenant tanpa rekening aktif: tidak ada yang berubah, rekening tetap dari pengetahuan AI.
        $instruction = $payment === 'transfer' && $total !== null && $lead->paid_at === null && PaymentInstructions::applies($lead->tenant)
            ? app(PaymentInstructions::class)->send($lead, $total, $actor) : null;

        return array_filter([
            'status' => 'tercatat',
            'pesan' => 'Pesanan tercatat'.($stage ? ' dan lead dipindah ke tahap '.$stage : '').'.',
            'kurir' => $option->courier,
            'ongkir' => $option->price,
            'ongkir_teks' => ShippingQuote::rupiah($option->price),
            'potongan_ongkir_teks' => $option->discount() > 0 ? ShippingQuote::rupiah($option->discount()) : null,
            'promo_ongkir' => $option->discount() > 0 ? $option->promo : null,
            'subtotal_produk' => $subtotal,
            'total' => $total,
            'total_teks' => $total !== null ? ShippingQuote::rupiah($total) : null,
            'tahap' => $stage,
            'instruksi_bayar' => $instruction['status'] ?? null,
            'nominal_transfer' => $instruction['nominal'] ?? null,
            'kode_unik' => $instruction['kode_unik'] ?? null,
        ], fn ($v) => $v !== null);
    }

    /**
     * The buyer has given everything an order needs (name, full address with RT/RW, or a house number or landmark without one,
     * product, colour or size, quantity) but has not confirmed it yet: the details go on the lead and it moves to
     * "Order masuk". Nothing is priced into the lead yet; the courier may not be chosen.
     */
    private function draft(Lead $lead, array $order, ShippingQuote $quote, User $actor, string $by): array
    {
        $address = trim((string) ($order['alamat'] ?? ''));
        $fullAddress = ClosedOrder::address($address, $order['kecamatan'] ?? null, $quote);

        // A closed order's details are not written over by a draft.
        if (ClosedOrder::closed($lead) && ($refused = self::refused($lead, ClosedOrder::content($quote->items, $fullAddress, null, $order['pembayaran'] ?? null), $order)) !== null) {
            return $refused;
        }

        $stage = DB::transaction(function () use ($lead, $order, $quote, $fullAddress, $actor, $by) {
            $lead->paymentFromChat = true;
            $lead->fill(array_filter(['name' => filled($order['nama'] ?? null) ? trim($order['nama']) : null]) + [
                'property_id' => $quote->items[0]->product?->getKey() ?? $lead->property_id,
                'variant' => implode('; ', array_filter(array_map(fn (ShippingItem $i) => count($quote->items) > 1 ? trim($i->name.' '.$i->variant) : $i->variant, $quote->items))) ?: null,
                'quantity' => array_sum(array_map(fn (ShippingItem $i) => $i->quantity, $quote->items)),
                'shipping_address' => $fullAddress,
                'shipping_province' => $quote->province,
                'order_items' => array_map(fn (ShippingItem $i) => $i->toArray(), $quote->items),
            ] + (in_array($order['pembayaran'] ?? null, self::PAYMENTS, true) && $order['pembayaran'] !== $lead->payment_type
                // What the buyer said so far, not yet confirmed: "Buat resi" asks the agent.
                ? ['payment_type' => $order['pembayaran'], 'payment_type_source' => 'chat'] : []))->save();

            $lead->activities()->create([
                'user_id' => $by === 'AI' ? null : $actor->getKey(),
                'type' => 'order_draft',
                'body' => "Format order lengkap dicatat oleh {$by}, menunggu konfirmasi pembeli: "
                    .implode(', ', array_map(fn (ShippingItem $i) => trim($i->name.' '.$i->variant).' x'.$i->quantity, $quote->items)).'. Kirim ke '.$fullAddress,
            ]);

            return $this->automation->orderDrafted($lead);
        });

        $this->structure($lead);

        return array_filter([
            'status' => 'draft_tercatat',
            'pesan' => 'Data pesanan dicatat'.($stage ? ' dan lead dipindah ke tahap '.$stage : '').'. Menunggu konfirmasi pembeli.',
            'tahap' => $stage,
        ], fn ($v) => $v !== null);
    }

    /**
     * The order priced with the admin's shipping (App\Ai\AdminAmounts): the courier the order names (else the one
     * priced, else the lead's or the shop's primary one), the items, city and province as far as they are known.
     * A destination the shipping cannot price (not found, "konfirmasi admin") does not stop the order. Null when no
     * item is known.
     */
    private static function adminQuote(Lead $lead, array $order, ShippingQuote $quote, ?string $courier, int $ongkir): ?ShippingQuote
    {
        $items = $quote->items !== [] ? $quote->items : Shipping::items((array) ($order['items'] ?? []));

        if ($items === []) {
            return null;
        }

        $name = $courier !== null ? ($quote->option($courier)?->courier ?? $courier)
            : ($quote->options[0]->courier ?? $quote->primaryCourier ?? (filled($lead->courier) ? $lead->courier : null) ?? ShippingSettings::of($lead->tenant)->primaryCourier() ?? 'Kurir toko');

        return $quote->copy([
            'status' => ShippingQuote::OK, 'message' => 'Ongkir dan total dari rincian admin di chat.', 'items' => $items,
            'options' => [new ShippingOption($name, $ongkir, null, null)],
            'city' => $quote->city ?? ($order['kota'] ?? null), 'province' => $quote->province ?? ($order['provinsi'] ?? $lead->shipping_province),
            // Typed by a person: never priced over (as a cost CS typed in the lead).
            'source' => ShippingSettings::MANUAL, 'sourceNote' => 'rincian admin di chat', 'primaryCourier' => null, 'adminReason' => null,
        ]);
    }

    /** Why the order is not written (App\Ai\ClosedOrder), or null to write it. */
    private static function refused(Lead $lead, array $isi, array $order): ?array
    {
        return match (ClosedOrder::verdict($lead, $isi, ($order['pesanan_baru'] ?? false) === true)) {
            ClosedOrder::SAME => ['status' => ClosedOrder::SAME, 'pesan' => ClosedOrder::SAME_RESULT],
            ClosedOrder::CHANGE => ['status' => ClosedOrder::CHANGE, 'pesan' => ClosedOrder::CHANGE_RESULT],
            default => null,
        };
    }

    /** The address just written, split into its parts and placed, so "Buat resi" finds the kelurahan. */
    private function structure(Lead $lead): void
    {
        try {
            app(ChatShippingDetails::class)->structure($lead);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Only forward: a lead already past payment, won or lost stays where it is. */
    private function moveToPayment(Lead $lead, User $actor): ?string
    {
        $target = Stage::query()->whereRaw('lower(name) = ?', [mb_strtolower(self::PAYMENT_STAGE)])->first();
        $current = $lead->stage;

        if ($target === null || $target->is($current) || ($current && (! $current->isOpen() || $current->position >= $target->position))) {
            return null;
        }

        ($this->move)($lead, $target, $actor);

        return $target->name;
    }
}
