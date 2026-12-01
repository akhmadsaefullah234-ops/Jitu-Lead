<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** To the platform owner: WhatsApp refuses the QR gateway (405). See App\WhatsApp\GatewayRejectedAlert. */
class WhatsAppGatewayRejected extends Mailable
{
    public function __construct(public string $channelName, public string $tenantName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Gateway WhatsApp ditolak WhatsApp (405)');
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.whatsapp-gateway-rejected', with: ['url' => url('/admin')]);
    }
}
