<?php

namespace App\Mail;

use App\Mail\Concerns\FromAgency;
use App\Mail\Contracts\ForAgencyBuyer;
use App\Models\Lead;
use App\Models\Tenant;
use App\Payments\PaymentInstructions;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "Bukti belum sesuai" (App\Digital\PaymentProofs::reject): a short note to the buyer to upload the transfer proof again
 * on the same page. No account numbers here.
 */
class DigitalPaymentProofRejected extends Mailable implements ForAgencyBuyer
{
    use FromAgency;

    public function __construct(public Tenant $tenant, public Lead $lead, public string $proofUrl) {}

    public function envelope(): Envelope
    {
        return $this->agencyEnvelope($this->tenant, 'Mohon unggah ulang bukti transfer '.(PaymentInstructions::productName($this->lead) ?: 'pesanan').' - '.$this->tenant->name);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.digital-payment-proof-rejected', with: [
            'tenant' => $this->tenant, 'lead' => $this->lead, 'product' => PaymentInstructions::productName($this->lead) ?: 'produk', 'proofUrl' => $this->proofUrl,
        ]);
    }
}
