<?php

namespace App\Mail;

use App\Agency\AgencyProfile;
use App\Mail\Concerns\FromAgency;
use App\Mail\Contracts\ForAgencyBuyer;
use App\Models\Lead;
use App\Models\Tenant;
use App\Shipping\ShippingQuote;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * To the buyer of a digital product paid by manual transfer (App\Payments\PaymentInstructions, from the form): the
 * product, the amount with its unique code, the agency's active accounts, the deadline and how to send the proof:
 * the upload page first (Prompt AK, App\Digital\PaymentProofs), WhatsApp only when the agency profile has a number.
 * The account numbers are only here and in the WhatsApp message, never in a log or the lead's activity.
 */
class DigitalPaymentInstructions extends Mailable implements ForAgencyBuyer
{
    use FromAgency;

    /** @param  list<string>  $accounts  "BCA 123 a.n. Nama" lines */
    public function __construct(public Tenant $tenant, public Lead $lead, public string $product, public int $amount, public ?int $code,
        public ?string $due, public array $accounts, public ?string $proofUrl = null) {}

    public function envelope(): Envelope
    {
        return $this->agencyEnvelope($this->tenant, 'Instruksi pembayaran '.$this->product.' dari '.$this->tenant->name);
    }

    public function content(): Content
    {
        $wa = AgencyProfile::for($this->tenant)->whatsapp();

        return new Content(markdown: 'mail.digital-payment-instructions', with: [
            'tenant' => $this->tenant, 'lead' => $this->lead, 'product' => $this->product, 'amount' => ShippingQuote::rupiah($this->amount),
            'code' => $this->code, 'due' => $this->due, 'accounts' => $this->accounts, 'wa' => $wa ? 'https://wa.me/'.$wa : null,
            'proofUrl' => $this->proofUrl,
        ]);
    }
}
