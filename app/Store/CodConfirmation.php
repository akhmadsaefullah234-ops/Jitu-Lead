<?php

namespace App\Store;

use App\Actions\RecordOrder;
use App\Ai\ClosedOrder;
use App\Ai\CodCheck;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\StoreOrder;
use App\Models\User;
use App\Models\WaMessage;
use App\Payments\PaymentInstructions;
use App\Shipping\ShippingQuote;
use Throwable;

/**
 * A COD order from the store waits for the buyer's OK on WhatsApp before it is packed (on by default, Toko online >
 * "COD perlu konfirmasi WhatsApp"): against fake COD orders typed with someone else's number. The order sits in
 * "Order masuk" with its stock held; the system sends the order check with the same closing sentence as the chat's
 * COD check (App\Ai\CodCheck::CLOSING). An OK or SESUAI from that number within 7 days (or the order number with an
 * OK, as the order page's WhatsApp button writes it), or CS pressing "Konfirmasi COD", records the order the usual
 * way (App\Actions\RecordOrder): stage, packing, resi. Must run inside the tenant.
 */
final class CodConfirmation
{
    public const WAITS_DAYS = 7;

    public const ORIGIN = 'store';

    public function __construct(private RecordOrder $record) {}

    public function message(StoreOrder $order, string $name, string $address): string
    {
        $lines = array_map(fn (array $l) => '- '.trim($l['name'].(filled($l['variant'] ?? null) ? ' ('.$l['variant'].')' : '')).' x '.$l['quantity'], (array) $order->items);

        return implode("\n", array_filter([
            '*Konfirmasi pesanan '.$order->number.'*',
            ...$lines,
            'Penerima: '.$name,
            'Alamat: '.$address,
            'Harga: '.ShippingQuote::rupiah((int) $order->subtotal),
            'Ongkir '.$order->courier.': '.ShippingQuote::rupiah((int) $order->shipping_cost),
            '*Total bayar: '.ShippingQuote::rupiah((int) $order->total).'*',
            'Pembayaran: *COD* (bayar saat paket diterima)',
            '',
            CodCheck::CLOSING,
        ], fn ($l) => $l !== null));
    }

    /** Sends the check. Null when it went out, else why not (the order page then offers the WhatsApp button). */
    public function send(StoreOrder $order, Lead $lead, User $actor, string $name, string $address): ?string
    {
        $why = app(PaymentInstructions::class)->deliver($lead, $actor, $this->message($order, $name, $address), self::ORIGIN);

        $lead->activities()->create([
            'type' => 'note',
            'body' => 'Pesanan toko '.$order->number.' (COD, total '.ShippingQuote::rupiah((int) $order->total).') menunggu OK pembeli di WhatsApp'
                .($why === null ? '; pesan konfirmasi dikirim sistem.' : '; pesan konfirmasi tidak terkirim otomatis ('.$why.'). Hubungi pembeli atau tunggu pembeli menekan tombol WhatsApp di halaman pesanan.'),
            'meta' => ['toko' => $order->getKey(), 'konfirmasi_cod' => $why === null],
        ]);

        return $why;
    }

    /** An inbound WhatsApp message: the OK to a waiting store COD order records it. Never breaks receiving the message. */
    public function inbound(Lead $lead, WaMessage $message): void
    {
        try {
            $order = StoreOrder::query()->where('lead_id', $lead->getKey())->where('status', StoreOrder::COD_CHECK)
                ->where('created_at', '>=', now()->subDays(self::WAITS_DAYS))->latest('id')->first();
            $text = trim((string) $message->body);

            if ($order === null || $text === '' || ! self::agrees($text, $order->number)) {
                return;
            }

            $this->confirm($order, null, 'pembeli membalas OK di WhatsApp');
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function agrees(string $text, string $number): bool
    {
        if (CodCheck::agrees($text)) {
            return true;
        }

        return str_contains(mb_strtoupper($text), mb_strtoupper($number)) && preg_match('/\b(ok|oke|sesuai|konfirmasi|setuju|benar)\b/iu', $text) === 1;
    }

    /** @return array{status: string, pesan: string} */
    public function confirm(StoreOrder $order, ?User $user, string $why): array
    {
        $lead = $order->lead;

        if ($lead === null || $order->status !== StoreOrder::COD_CHECK) {
            return ['status' => 'tidak_berlaku', 'pesan' => 'Pesanan ini tidak sedang menunggu konfirmasi COD.'];
        }

        $actor = $user ?? $lead->owner ?? $lead->tenant->activeUsers()->wherePivot('role', Role::Admin->value)->first();
        $result = ($this->record)($lead, (array) $order->crm_order + ['pembayaran' => 'cod', 'toko' => $order->getKey()], $actor, $user ? 'agen' : 'toko');

        if (in_array($result['status'] ?? null, ['tercatat', ClosedOrder::SAME], true)) {
            $order->forceFill(['status' => StoreOrder::RECORDED])->save();
            $lead->activities()->create(['user_id' => $user?->getKey(), 'type' => 'note', 'body' => 'Pesanan toko '.$order->number.' COD dikonfirmasi ('.$why.').', 'meta' => ['toko' => $order->getKey()]]);
        }

        return ['status' => (string) ($result['status'] ?? 'gagal'), 'pesan' => (string) ($result['pesan'] ?? '')];
    }
}
