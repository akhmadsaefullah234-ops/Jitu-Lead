<?php

namespace App\Mail\Concerns;

use App\Mail\AgencySenders;
use App\Models\Tenant;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A buyer's email that reads as the agency's (App\Mail\Contracts\ForAgencyBuyer):
 * - with an active agency sender (Prompt AJ, App\Mail\AgencySenders): its own name and address, e.g.
 *   "Quickers" <pesanan@quicker.jitulead.com>, replies to its Reply-To or the agency's email;
 * - otherwise, or on the one retry after that sender was refused ($platformSender): the platform's sending address
 *   (MAIL_FROM_ADDRESS) with the agency's name shown, replies to the agency's own email (Profil agensi), as before.
 *
 * Send these through App\Mail\AgencyMailer, which does the retry.
 */
trait FromAgency
{
    /** Set by App\Mail\AgencyMailer for the retry after the agency sender was refused. */
    public bool $platformSender = false;

    public function agencyTenant(): Tenant
    {
        return $this->tenant;
    }

    public function withPlatformSender(): static
    {
        $mail = clone $this;
        $mail->platformSender = true;

        return $mail;
    }

    /** True when this email goes out from the agency's own sender. */
    protected function sendsAsAgency(): bool
    {
        return ! $this->platformSender && AgencySenders::active($this->agencyTenant()) !== null;
    }

    protected function agencyEnvelope(Tenant $tenant, string $subject): Envelope
    {
        $sender = $this->platformSender ? null : AgencySenders::active($tenant);
        $reply = AgencySenders::replyTo($tenant, $sender);
        $name = $sender?->name ?: $tenant->name;

        return new Envelope(
            from: new Address($sender?->address ?? (string) config('mail.from.address'), $name),
            replyTo: $reply !== null ? [new Address($reply, $name)] : [],
            subject: $subject,
        );
    }
}
