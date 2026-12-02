<?php

namespace App\Actions;

use App\Ai\DigitalTools;
use App\Automation\DigitalStageAutomation;
use App\Automation\DigitalStages;
use App\Models\Lead;
use App\Models\User;
use App\Payments\DigitalCheckout;
use App\Payments\PaymentInstructions;
use App\Shipping\ShippingQuote;
use Illuminate\Support\Facades\DB;

/**
 * Writes a digital purchase onto its lead (industry "digital"): product, quantity, the items and the total priced
 * again from the catalogue, the buyer's email and device. No address, courier or shipping cost. A confirmed purchase
 * moves the lead to "Menunggu pembayaran" (Pengaturan > Otomatisasi tahap) and, when the agency filled in its bank
 * accounts, the system sends the transfer instructions. Nothing here marks a purchase paid.
 */
class RecordPurchase
{
    public function __construct(private DigitalStageAutomation $automation) {}

    /**
     * @param  array{items?: list<array>, status?: ?string, nama?: ?string, email?: ?string, perangkat?: ?string}  $purchase
     * @param  bool  $email  the transfer instructions also go to the buyer's email (the digital purchase form)
     * @return array{status: string, pesan: string, total?: ?int, tahap?: ?string}
     */
    public function __invoke(Lead $lead, array $purchase, User $actor, string $by = 'agen', bool $email = false): array
    {
        $priced = DigitalTools::price((array) ($purchase['items'] ?? []));

        if ($priced['lines'] === []) {
            return ['status' => 'produk_belum_jelas', 'pesan' => 'Produk tidak ditemukan di katalog.'];
        }

        $confirmed = ($purchase['status'] ?? null) === DigitalTools::CONFIRMED;
        $lines = $priced['lines'];
        $total = $priced['total'];
        $summary = collect($lines)->map(fn ($l) => $l['name'].' x'.$l['quantity'])->implode(', ');
        $buyerEmail = filled($purchase['email'] ?? null) && filter_var(trim((string) $purchase['email']), FILTER_VALIDATE_EMAIL) ? trim((string) $purchase['email']) : null;
        // The same purchase confirmed again (the AI after the form, or a second confirmation): no second instruction.
        $sentBefore = $confirmed && self::instructionSent($lead, $total);

        $stage = DB::transaction(function () use ($lead, $purchase, $lines, $total, $summary, $buyerEmail, $confirmed, $actor, $by) {
            $lead->paymentFromChat = true;
            $lead->fill(array_filter([
                'name' => filled($purchase['nama'] ?? null) ? trim((string) $purchase['nama']) : null,
                // An email already on the lead is kept: only an empty one is filled from the chat.
                'email' => blank($lead->email) ? $buyerEmail : null,
                'device' => filled($purchase['perangkat'] ?? null) ? mb_substr(trim((string) $purchase['perangkat']), 0, 60) : null,
            ]) + [
                'property_id' => $lines[0]['product_id'],
                'quantity' => array_sum(array_column($lines, 'quantity')),
                'order_items' => array_map(fn ($l) => ['product_id' => $l['product_id'], 'name' => $l['name'], 'variant' => null, 'quantity' => $l['quantity'], 'price' => $l['price']], $lines),
            ] + ($confirmed ? [
                // Paid through iPaymu (QRIS / virtual account) when the agency switched it on, else by transfer.
                'payment_type' => $payment = DigitalCheckout::applies($lead->tenant) ? 'other' : 'transfer',
                'payment_type_source' => $lead->payment_type === $payment ? $lead->payment_type_source : 'chat',
                'deal_value' => $total ?? $lead->deal_value,
            ] : []))->save();

            $lead->activities()->create([
                'user_id' => $by === 'AI' ? null : $actor->getKey(),
                'type' => $confirmed ? 'purchase_recorded' : 'purchase_draft',
                'body' => ($confirmed ? "Pembelian dicatat oleh {$by}: " : "Pembelian dicatat oleh {$by}, menunggu konfirmasi pembeli: ")
                    .$summary.($total !== null ? ', total '.ShippingQuote::rupiah($total) : ', harga belum diisi di katalog'),
                'meta' => ['total' => $total, 'items' => $lines],
            ]);

            return $confirmed ? $this->automation->purchaseRecorded($lead) : null;
        });

        // Pembayaran otomatis (iPaymu) first: the system sends a QRIS/VA payment link. Else, agencies with an active bank
        // account (Pengaturan > Pembayaran) get the transfer instructions written and sent by the system.
        $gateway = $confirmed && $total !== null && $lead->paid_at === null && DigitalCheckout::applies($lead->tenant);
        $instruction = match (true) {
            $gateway => app(DigitalCheckout::class)->start($lead->refresh(), $total, $actor),
            $sentBefore => ['status' => 'sudah_dikirim', 'nominal' => (int) $lead->payment_amount, 'kode_unik' => $lead->payment_unique_code],
            $confirmed && $total !== null && $lead->paid_at === null && PaymentInstructions::applies($lead->tenant) => app(PaymentInstructions::class)->send($lead, $total, $actor, $email),
            default => null,
        };

        return array_filter([
            'status' => $confirmed ? 'tercatat' : 'draft_tercatat',
            'pesan' => ($confirmed ? 'Pembelian tercatat' : 'Pembelian dicatat, menunggu konfirmasi pembeli').($stage ? ' dan lead dipindah ke tahap '.$stage : '').'.',
            'total' => $total,
            'total_teks' => $total !== null ? ShippingQuote::rupiah($total) : null,
            'tahap' => $stage,
            'instruksi_bayar' => $instruction['status'] ?? null,
            'nominal_transfer' => $instruction['nominal'] ?? null,
            'kode_unik' => $instruction['kode_unik'] ?? null,
            'tautan_bayar' => $gateway && isset($instruction['url']) ? 'dikirim_sistem' : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * The system already sent the transfer instructions for this same total, the lead is unpaid and still waiting for
     * the payment: confirming the purchase again sends nothing new.
     */
    public static function instructionSent(Lead $lead, ?int $total): bool
    {
        $lead->loadMissing('stage');

        return $total !== null && $lead->paid_at === null && $lead->payment_instruction_sent_at !== null && $lead->payment_amount !== null
            && (int) $lead->payment_amount - (int) $lead->payment_unique_code === $total
            && (new DigitalStages)->is($lead->stage, DigitalStages::PAYMENT);
    }
}
