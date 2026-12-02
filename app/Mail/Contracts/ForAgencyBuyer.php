<?php

namespace App\Mail\Contracts;

use App\Models\Tenant;

/**
 * An email to an agency's buyer or customer (instruksi bayar, akses digital, pengingat bayar, and any such email
 * added later): it goes out from the agency's sender when one is active (Prompt AJ). Implement it with
 * App\Mail\Concerns\FromAgency and send it with App\Mail\AgencyMailer, never Mail::to() directly.
 * Platform emails (trial, billing, campaigns, login, notices to agency staff or the owner) do not implement it.
 */
interface ForAgencyBuyer
{
    public function agencyTenant(): Tenant;

    /** A copy that goes out from the platform sender, for the one retry after the agency sender was refused. */
    public function withPlatformSender(): static;
}
