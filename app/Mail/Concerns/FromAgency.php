<?php

namespace App\Mail\Concerns;

use App\Agency\AgencyProfile;
use App\Models\Tenant;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A buyer's email that reads as the agency's: the platform's sending address (MAIL_FROM_ADDRESS) with the agency's
 * name shown, and replies going to the agency's own email (Pengaturan > Profil agensi) when it has one.
 */
trait FromAgency
{
    protected function agencyEnvelope(Tenant $tenant, string $subject): Envelope
    {
        $reply = AgencyProfile::for($tenant)->email();

        return new Envelope(
            from: new Address((string) config('mail.from.address'), $tenant->name),
            replyTo: $reply !== null ? [new Address($reply, $tenant->name)] : [],
            subject: $subject,
        );
    }
}
