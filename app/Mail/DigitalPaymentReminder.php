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
 * The follow-up "Pengingat bayar" of a digital agency by email (App\Actions\RunFollowUps): the rule's own text, the
 * amount still awaited and the deadline, and the button to the upload page (Prompt AK). No account numbers: those stay
 * in the instructions sent before.
 */
class DigitalPaymentReminder extends Mailable implements ForAgencyBuyer
{
    use FromAgency;

    public function __construct(public Tenant $tenant, public Lead $lead, public string $text, public ?string $due = null, public ?string $proofUrl = null) {}

    public function envelope(): Envelope
    {
        return $this->agencyEnvelope($this->tenant, 'Pengingat pembayaran '.($this->lead->property?->name ?? 'pesanan').' dari '.$this->tenant->name);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.digital-payment-reminder', with: [
            'tenant' => $this->tenant, 'lead' => $this->lead, 'text' => $this->text, 'due' => $this->due, 'proofUrl' => $this->proofUrl,
            'wa' => ($wa = AgencyProfile::for($this->tenant)->whatsapp()) ? 'https://wa.me/'.$wa : null,
            'amount' => $this->lead->payment_amount !== null ? ShippingQuote::rupiah((int) $this->lead->payment_amount) : null,
        ]);
    }
}
