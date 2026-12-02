<?php

namespace App\Digital;

use App\Actions\RecordPurchase;
use App\Ai\DigitalTools;
use App\Automation\DigitalStageAutomation;
use App\Automation\DigitalStages;
use App\Enums\Role;
use App\LeadForms\FormTemplates;
use App\Models\Lead;
use App\Models\LeadForm;
use App\Models\Tenant;
use App\Payments\DigitalCheckout;
use App\Payments\PaymentInstructions;
use App\Push\Alerts;
use Throwable;

/**
 * The "Pembelian produk digital" form of a digital agency paid by manual transfer: sending it is the buyer's
 * confirmed purchase. The purchase is recorded from the catalogue (App\Actions\RecordPurchase), the lead moves to
 * "Menunggu pembayaran", and the system sends the transfer instructions by email and WhatsApp. Payment is still only
 * ever confirmed by a person ("Pembayaran diterima").
 *
 * Nothing is sent, and the lead is flagged for an admin with the reason, when the product is unknown, has no price
 * or nothing to deliver, or the agency has no active account. The same buyer sending the form again while the
 * purchase waits for payment gets no second purchase or instruction. With Pembayaran otomatis (iPaymu) on, this does
 * nothing: the iPaymu flow applies. Runs inside the tenant.
 */
final class FormPurchase
{
    public static function applies(Tenant $tenant, LeadForm $form): bool
    {
        return $tenant->industry()->key === 'digital' && $form->template === FormTemplates::DIGITAL_PURCHASE && ! DigitalCheckout::applies($tenant);
    }

    /** @return string what happened, for tests and the log: tercatat, ganda, sudah_lunas, ditandai */
    public function __invoke(Lead $lead): string
    {
        $lead->refresh()->load(['property', 'stage', 'tenant']);
        $stages = new DigitalStages;

        if ($lead->paid_at !== null) {
            $this->flag($lead, 'pembeli ini sudah lunas sebelumnya; cek apakah ini pembelian baru');

            return 'sudah_lunas';
        }

        $total = DigitalTools::price([['product_id' => $lead->property_id, 'jumlah' => max(1, (int) $lead->quantity)]])['total'];

        if ($stages->is($lead->stage, DigitalStages::PAYMENT) && $lead->payment_amount !== null) {
            $lead->activities()->create(['type' => 'note', 'body' => 'Formulir pembelian dikirim lagi oleh pembeli yang sama: pembelian dan instruksi bayar tidak dibuat ulang.']);

            return 'ganda';
        }

        $why = match (true) {
            $lead->property === null => 'produk di formulir tidak ada di katalog',
            $total === null => 'produk '.$lead->property->name.' belum punya harga di katalog',
            ! DigitalAccesses::hasTarget($lead) => 'produk '.$lead->property->name.' belum punya berkas atau tautan akses di katalog',
            ! PaymentInstructions::applies($lead->tenant) => 'belum ada rekening aktif di Pengaturan & Alat > Pembayaran',
            default => null,
        };

        $actor = $lead->owner ?? $lead->tenant->activeUsers()->wherePivot('role', Role::Admin->value)->first();

        if ($why !== null || $actor === null) {
            $this->flag($lead, $why ?? 'tidak ada admin aktif');

            return 'ditandai';
        }

        // A buyer who let an earlier purchase lapse ("Tidak jadi bayar") starts over, as when they write again.
        app(DigitalStageAutomation::class)->reopenForPurchase($lead);

        app(RecordPurchase::class)($lead->refresh(), [
            'items' => [['product_id' => $lead->property_id, 'jumlah' => max(1, (int) $lead->quantity)]],
            'status' => DigitalTools::CONFIRMED,
        ], $actor, 'formulir', email: true);

        return 'tercatat';
    }

    /** Written on the lead and pushed to its owner and the admins: no purchase, nothing sent to the buyer. */
    private function flag(Lead $lead, string $why): void
    {
        $lead->activities()->create(['type' => 'purchase_needs_admin', 'body' => "Pembelian dari formulir belum dicatat otomatis: {$why}. Instruksi bayar tidak dikirim; lanjutkan manual.",
            'meta' => ['alasan' => $why]]);

        try {
            app(Alerts::class)->purchaseNeedsAdmin($lead, $why);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
