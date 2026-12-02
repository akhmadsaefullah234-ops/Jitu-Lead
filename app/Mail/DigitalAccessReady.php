<?php

namespace App\Mail;

use App\Mail\Concerns\FromAgency;
use App\Mail\Contracts\ForAgencyBuyer;
use App\Models\Lead;
use App\Models\Tenant;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * To the buyer of a digital product: the signed access link, after iPaymu (App\Automation\DigitalStageAutomation)
 * or after a person pressed "Pembayaran diterima". The latter passes the download limit and is sent in the agency's
 * name (App\Mail\Concerns\FromAgency); the iPaymu email is as it was, unless the agency has an active sender (Prompt AJ).
 */
class DigitalAccessReady extends Mailable implements ForAgencyBuyer
{
    use FromAgency;

    public function __construct(public Tenant $tenant, public Lead $lead, public string $link, public int $days, public ?int $downloads = null) {}

    public function envelope(): Envelope
    {
        $subject = 'Akses '.($this->lead->property?->name ?? 'produk').' dari '.$this->tenant->name;

        return $this->downloads !== null || $this->sendsAsAgency() ? $this->agencyEnvelope($this->tenant, $subject) : new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.digital-access-ready', with: [
            'tenant' => $this->tenant, 'lead' => $this->lead, 'link' => $this->link, 'days' => $this->days, 'downloads' => $this->downloads,
        ]);
    }
}
