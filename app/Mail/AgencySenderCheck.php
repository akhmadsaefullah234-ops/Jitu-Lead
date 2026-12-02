<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** "Kirim email uji" on /admin > Agensi > Email pengirim (Prompt AJ): one email to the platform owner from the agency's sender. */
class AgencySenderCheck extends Mailable
{
    public function __construct(public string $agency, public string $senderName, public string $senderAddress, public ?string $reply = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address($this->senderAddress, $this->senderName),
            replyTo: $this->reply !== null ? [new Address($this->reply, $this->senderName)] : [],
            subject: "Email uji pengirim {$this->agency}",
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.agency-sender-check', with: [
            'agency' => $this->agency, 'name' => $this->senderName, 'address' => $this->senderAddress, 'replyTo' => $this->reply,
        ]);
    }
}
