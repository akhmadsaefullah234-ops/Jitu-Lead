<?php

namespace App\Mail;

use App\Agency\AgencyProfile;
use App\Models\AgencySender;
use App\Models\Store;
use App\Models\Tenant;
use App\Store\StoreHosts;

/**
 * Email pengirim per agensi (Prompt AJ). Which address an agency's buyer emails come from:
 * - the agency's own sender (e.g. "Quickers" <pesanan@quicker.jitulead.com>) only while the platform owner has ticked
 *   "Domain sudah diverifikasi di Resend" and the address still passes the rules below;
 * - otherwise the platform sender, exactly as before.
 *
 * Address rules: the part after @ is either {subdomain}.MAIL_AGENCY_DOMAIN (one label, StoreHosts::validSubdomain,
 * never the bare domain or a system name) or another domain the owner marks verified. A domain is used by one agency
 * only, and a jitulead.com subdomain may not be another agency's store subdomain.
 */
final class AgencySenders
{
    public static function baseDomain(): string
    {
        return StoreHosts::normalize((string) config('mail.agency_domain'));
    }

    public static function of(Tenant|int $tenant): ?AgencySender
    {
        return AgencySender::query()->where('tenant_id', $tenant instanceof Tenant ? $tenant->getKey() : $tenant)->first();
    }

    /** The sender buyer emails of this agency use now, or null for the platform sender. */
    public static function active(Tenant $tenant): ?AgencySender
    {
        $sender = self::of($tenant);

        return $sender !== null && $sender->verified && self::problem($tenant, $sender->address, true) === null ? $sender : null;
    }

    /** Where a buyer's reply goes: the sender's Reply-To, else the agency's email on Profil agensi. */
    public static function replyTo(Tenant $tenant, ?AgencySender $sender): ?string
    {
        $reply = $sender?->reply_to;

        return filled($reply) ? $reply : AgencyProfile::for($tenant)->email();
    }

    public static function domainOf(string $address): string
    {
        $at = strrpos($address, '@');

        return $at === false ? '' : StoreHosts::normalize(substr($address, $at + 1));
    }

    /**
     * Why this address may not be the agency's sender, or null when it may.
     *
     * @param  bool  $verified  the owner's "Domain sudah diverifikasi di Resend"; a domain outside MAIL_AGENCY_DOMAIN needs it
     */
    public static function problem(Tenant $tenant, string $address, bool $verified): ?string
    {
        $address = mb_strtolower(trim($address));

        if (! filter_var($address, FILTER_VALIDATE_EMAIL) || preg_match('/^[a-z0-9._+-]+@[a-z0-9.-]+$/', $address) !== 1) {
            return 'Alamat email tidak valid.';
        }

        $domain = self::domainOf($address);
        $base = self::baseDomain();

        if ($base !== '' && $domain === $base) {
            return "Tidak boleh memakai {$base} langsung; pakai subdomain agensi, misalnya nama-toko.{$base}.";
        }

        if ($base !== '' && str_ends_with($domain, '.'.$base)) {
            $sub = substr($domain, 0, -strlen('.'.$base));

            if (! StoreHosts::validSubdomain($sub)) {
                return "Subdomain \"{$sub}\" tidak valid atau dipakai sistem. Pakai satu kata: huruf kecil, angka, tanda hubung.";
            }

            $store = Store::query()->withoutGlobalScopes()->where('subdomain', $sub)->where('tenant_id', '!=', $tenant->getKey())->exists();

            if ($store) {
                return "Subdomain \"{$sub}\" adalah toko agensi lain.";
            }
        } else {
            if (! StoreHosts::validDomain($domain)) {
                return 'Domain tidak valid.';
            }

            if (! $verified) {
                return "Domain selain {$base} hanya boleh dipakai setelah diverifikasi di Resend. Centang penandanya bila sudah.";
            }

            if (Store::query()->withoutGlobalScopes()->where('domain', $domain)->where('tenant_id', '!=', $tenant->getKey())->exists()) {
                return 'Domain ini milik toko agensi lain.';
            }
        }

        if (AgencySender::query()->where('domain', $domain)->where('tenant_id', '!=', $tenant->getKey())->exists()) {
            return 'Domain ini sudah dipakai pengirim agensi lain.';
        }

        return null;
    }
}
