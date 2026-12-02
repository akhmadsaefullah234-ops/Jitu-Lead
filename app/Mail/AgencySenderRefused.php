<?php

namespace App\Mail;

use App\Filament\Admin\Resources\Tenants\TenantResource;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** To the platform owner, at most once a day per agency: its sender was refused, buyers got the platform sender (Prompt AJ). */
class AgencySenderRefused extends Mailable
{
    public function __construct(public string $agency, public string $address, public string $reason) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Email pengirim {$this->agency} ditolak, dikirim dari pengirim platform");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.owner-alert', with: [
            'headline' => "Email pengirim {$this->agency} ({$this->address}) ditolak layanan email.",
            'details' => [
                'Agensi' => $this->agency,
                'Pengirim agensi' => $this->address,
                'Alasan' => $this->reason,
                'Yang terjadi' => 'Email ke pembeli tetap terkirim, dari pengirim platform. Pemberitahuan ini dikirim sekali per hari per agensi.',
                'Langkah' => 'Cek domainnya di Resend (status Verified), atau matikan "Domain sudah diverifikasi di Resend" di Agensi > Email pengirim.',
            ],
            'url' => TenantResource::getUrl('index', ['tableSearch' => $this->agency], panel: 'admin'),
            'linkLabel' => 'Buka daftar agensi',
        ]);
    }
}
