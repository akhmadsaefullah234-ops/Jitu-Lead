<?php

namespace App\Mail;

use App\Mail\Contracts\ForAgencyBuyer;
use App\Models\Lead;
use App\Models\Tenant;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Sends an email to an agency's buyer (App\Mail\Contracts\ForAgencyBuyer), Prompt AJ.
 *
 * With an active agency sender the email goes out from it. When the mail service refuses it (typically: the domain is
 * not verified in Resend yet), it is sent again once from the platform sender, the lead gets an activity
 * "Email dikirim dari pengirim platform karena …", and the platform owner is told once per agency per day.
 * Nothing about the recipient or the content is logged. A failure of the retry is thrown, as a plain send would be.
 */
final class AgencyMailer
{
    public static function send(string $to, Mailable&ForAgencyBuyer $mail, ?Lead $lead = null): void
    {
        $tenant = $mail->agencyTenant();
        $sender = AgencySenders::active($tenant);

        if ($sender === null) {
            Mail::to($to)->send($mail);

            return;
        }

        $retry = $mail->withPlatformSender();

        try {
            Mail::to($to)->send($mail);

            return;
        } catch (TransportExceptionInterface $e) {
            $reason = self::reason($e, $sender->address);
        }

        Log::warning('Pengirim agensi ditolak, dikirim ulang dari pengirim platform', [
            'tenant_id' => $tenant->getKey(), 'sender_domain' => $sender->domain, 'mail' => class_basename($mail), 'reason' => $reason,
        ]);
        self::tellOwner($tenant, $sender->address, $reason);

        Mail::to($to)->send($retry);

        $lead?->activities()->create(['type' => 'email_platform_sender', 'body' => 'Email dikirim dari pengirim platform karena '.$reason.'.',
            'meta' => ['mail' => class_basename($mail)]]);
    }

    /** "pengirim agensi pesanan@quicker.jitulead.com ditolak layanan email (kode 550)": the code only, never the server's text. */
    public static function reason(Throwable $e, string $address): string
    {
        $code = preg_match('/\b([45]\d\d)\b/', $e->getMessage(), $m) ? $m[1] : (($e->getCode() >= 400 && $e->getCode() < 600) ? (string) $e->getCode() : null);

        return 'pengirim agensi '.$address.' ditolak layanan email'.($code !== null ? " (kode {$code})" : '').'; cek verifikasi domainnya di Resend';
    }

    private static function tellOwner(Tenant $tenant, string $address, string $reason): void
    {
        $to = config('jitu.support_email');

        if (blank($to) || ! Cache::add('agency-sender-refused:'.$tenant->getKey().':'.now()->toDateString(), true, now()->addDay())) {
            return;
        }

        try {
            Mail::to($to)->send(new AgencySenderRefused($tenant->name, $address, $reason));
        } catch (Throwable $e) {
            report(new \RuntimeException('Pemberitahuan pengirim agensi ditolak gagal dikirim: '.$e::class));
        }
    }
}
