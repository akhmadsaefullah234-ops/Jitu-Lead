<?php

namespace App\Mail;

use App\Filament\Pages\Inbox;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use App\Models\Tenant;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A buyer waiting to pay sent a picture (App\Automation\StageAutomation, rule 3), or a digital buyer uploaded a proof
 * on the upload page (App\Digital\PaymentProofs, $uploaded): then the button opens the lead page with the file.
 */
class PaymentProofReceived extends Mailable
{
    /** @param  string  $next  what "Pembayaran diterima" leads to; a shop's order goes on to packing */
    public function __construct(public Tenant $tenant, public Lead $lead, public string $next = 'agar pesanan lanjut ke tahap dikemas dan dikirim', public bool $uploaded = false) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Bukti transfer masuk dari {$this->lead->name}, perlu dicek");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.payment-proof-received', with: [
            'tenant' => $this->tenant,
            'lead' => $this->lead,
            'next' => $this->next,
            'uploaded' => $this->uploaded,
            'url' => $this->uploaded ? LeadResource::getUrl('edit', ['record' => $this->lead], panel: 'app', tenant: $this->tenant)
                : Inbox::getUrl(['lead' => $this->lead->getKey()], panel: 'app', tenant: $this->tenant),
        ]);
    }
}
