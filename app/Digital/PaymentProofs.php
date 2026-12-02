<?php

namespace App\Digital;

use App\Automation\DigitalStageAutomation;
use App\Mail\AgencyMailer;
use App\Mail\DigitalPaymentProofRejected;
use App\Models\Lead;
use App\Models\PaymentProof;
use App\Models\PaymentProofLink;
use App\Models\User;
use App\Support\CurrentTenant;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * Bukti transfer lewat halaman unggah (Prompt AK): a digital buyer paying by manual transfer gets a signed page
 * /bukti/{token} in the instructions and reminder emails, valid until the payment deadline plus GRACE_DAYS, where a
 * photo or PDF of the transfer can be sent without WhatsApp.
 *
 * - Files go to the private "proofs" disk under {tenant}/{lead}/ with a random name, after the content itself is
 *   checked (a picture really is a picture, a PDF really is a PDF); they are never served publicly.
 * - An upload flags the lead like a picture in the chat (payment_proof_at, activity, push and email to the admin and
 *   the lead's owner, App\Automation\DigitalStageAutomation::proofUploaded). It never marks the purchase paid and is
 *   never read by the AI: "Pembayaran diterima" stays a person's press.
 * - "Bukti belum sesuai" (reject()) sets the waiting files aside and emails the buyer the same page to upload again.
 *
 * Only for industry "digital"; account numbers are shown on the page but never written to a log or the activity.
 */
final class PaymentProofs
{
    public const DISK = 'proofs';

    public const MAX_KB = 5120;

    /** Files waiting for a check per purchase; rejected ones do not count. */
    public const MAX_WAITING = 3;

    /** All files ever sent for one purchase, rejected included: a stop for spam. */
    public const MAX_TOTAL = 9;

    public const GRACE_DAYS = 3;

    /** A purchase without a payment deadline: the page stays open this long, plus GRACE_DAYS. */
    public const NO_DEADLINE_DAYS = 7;

    public const MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    public function __construct(private CurrentTenant $current) {}

    public static function applies(?Lead $lead): bool
    {
        return $lead !== null && $lead->tenant?->industry()->key === 'digital';
    }

    /** The purchase's upload page (made or kept open until the deadline plus GRACE_DAYS); null when it does not apply. */
    public function link(Lead $lead, bool $again = false): ?PaymentProofLink
    {
        if (! self::applies($lead) || $lead->paid_at !== null) {
            return null;
        }

        $until = $this->until($lead, $again);
        $link = PaymentProofLink::query()->withoutGlobalScopes()->where('tenant_id', $lead->tenant_id)->where('lead_id', $lead->getKey())->latest('id')->first();

        if ($link === null) {
            return $this->current->run($lead->tenant, fn () => PaymentProofLink::query()->create([
                'tenant_id' => $lead->tenant_id, 'lead_id' => $lead->getKey(), 'token' => Str::random(40), 'expires_at' => $until,
            ]));
        }

        if ($link->expires_at->lt($until)) {
            $link->forceFill(['expires_at' => $until])->save();
        }

        return $link;
    }

    /** The signed address of the page, for the emails; null when it does not apply or cannot be made. */
    public function urlFor(Lead $lead, bool $again = false): ?string
    {
        try {
            $link = $this->link($lead, $again);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return $link ? self::url($link) : null;
    }

    public static function url(PaymentProofLink $link): string
    {
        return URL::temporarySignedRoute('digital.proof', $link->expires_at, ['token' => $link->token]);
    }

    /** @return Collection<int, PaymentProof> the files still waiting for a check, oldest first */
    public static function waiting(Lead $lead): Collection
    {
        return PaymentProof::query()->withoutGlobalScopes()->where('tenant_id', $lead->tenant_id)->where('lead_id', $lead->getKey())
            ->whereNull('rejected_at')->oldest('id')->get();
    }

    /** @return Collection<int, PaymentProof> every file of the lead, newest first (the lead page) */
    public static function all(Lead $lead): Collection
    {
        return PaymentProof::query()->withoutGlobalScopes()->where('tenant_id', $lead->tenant_id)->where('lead_id', $lead->getKey())->latest('id')->get();
    }

    /** Why this page takes no more files; null when it does. */
    public static function full(PaymentProofLink $link): ?string
    {
        $proofs = PaymentProof::query()->withoutGlobalScopes()->where('payment_proof_link_id', $link->getKey());

        return match (true) {
            (clone $proofs)->count() >= self::MAX_TOTAL => 'Batas unggahan untuk pembelian ini sudah tercapai. Hubungi admin.',
            (clone $proofs)->whereNull('rejected_at')->count() >= self::MAX_WAITING => 'Sudah '.self::MAX_WAITING.' berkas terkirim dan sedang diperiksa admin.',
            default => null,
        };
    }

    /**
     * The real type of the file, from its content (never its name or the browser's word): one of MIMES, or null when
     * it is not a picture or a PDF, or claims to be one it is not.
     */
    public static function realType(UploadedFile $file): ?string
    {
        $path = $file->getRealPath();

        if ($path === false || ! is_file($path)) {
            return null;
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        if (! isset(self::MIMES[$mime])) {
            return null;
        }

        if ($mime === 'application/pdf') {
            $head = (string) file_get_contents($path, false, null, 0, 5);

            return $head === '%PDF-' ? $mime : null;
        }

        $info = @getimagesize($path);

        return is_array($info) && ($info['mime'] ?? null) === $mime && ($info[0] ?? 0) > 0 && ($info[1] ?? 0) > 0 ? $mime : null;
    }

    /**
     * Keeps the file and flags the lead for a person. Must be called with a file already checked by realType().
     */
    public function store(PaymentProofLink $link, UploadedFile $file, string $mime, ?string $note, ?string $ip): PaymentProof
    {
        $lead = $link->lead;
        $name = Str::random(40).'.'.self::MIMES[$mime];
        $dir = $link->tenant_id.'/'.$lead->getKey();

        Storage::disk(self::DISK)->putFileAs($dir, $file, $name);

        $proof = PaymentProof::query()->create([
            'tenant_id' => $link->tenant_id, 'lead_id' => $lead->getKey(), 'payment_proof_link_id' => $link->getKey(),
            'path' => $dir.'/'.$name, 'mime' => $mime, 'size' => (int) $file->getSize(),
            'note' => filled($note) ? Str::limit(trim((string) $note), 500, '') : null, 'ip' => $ip !== null ? Str::limit($ip, 45, '') : null,
        ]);

        app(DigitalStageAutomation::class)->proofUploaded($lead, $proof);

        return $proof;
    }

    /**
     * "Bukti belum sesuai": the waiting files are set aside, the lead's flag is cleared, and the buyer gets a short
     * email asking for a new upload on the same page. Must run inside the tenant.
     *
     * @return string what happened, for the person who pressed it
     */
    public function reject(Lead $lead, User $actor): string
    {
        $waiting = self::waiting($lead);

        if ($lead->paid_at !== null) {
            return 'Pembayaran lead ini sudah diterima; tidak ada yang diubah.';
        }

        PaymentProof::query()->whereKey($waiting->modelKeys())->update(['rejected_at' => now(), 'rejected_by' => $actor->getKey()]);
        $lead->forceFill(['payment_proof_at' => null])->save();

        $mailed = false;
        $url = $this->urlFor($lead, again: true);

        if ($url !== null && filter_var((string) $lead->email, FILTER_VALIDATE_EMAIL)) {
            try {
                AgencyMailer::send($lead->email, new DigitalPaymentProofRejected($this->current->get() ?? $lead->tenant, $lead, $url), $lead);
                $mailed = true;
            } catch (Throwable $e) {
                report($e);
            }
        }

        $lead->activities()->create(['user_id' => $actor->getKey(), 'type' => 'payment_proof_rejected',
            'body' => 'Bukti transfer belum sesuai (dicek oleh '.$actor->name.')'.($mailed ? '; pembeli diminta mengunggah ulang lewat email.' : '; email ke pembeli tidak terkirim, hubungi pembeli.'),
            'meta' => ['berkas' => $waiting->count(), 'email' => $mailed]]);

        return $mailed ? 'Pembeli diminta mengunggah ulang bukti transfer lewat email.' : 'Bukti ditandai belum sesuai, tetapi email ke pembeli tidak terkirim. Hubungi pembeli.';
    }

    /** The deadline plus GRACE_DAYS; a page sent again after that ("Bukti belum sesuai") gets GRACE_DAYS from now. */
    private function until(Lead $lead, bool $again): CarbonInterface
    {
        $until = ($lead->payment_due_at ?? now()->addDays(self::NO_DEADLINE_DAYS))->copy()->addDays(self::GRACE_DAYS);

        return $again && $until->lt(now()->addDays(self::GRACE_DAYS)) ? now()->addDays(self::GRACE_DAYS) : $until;
    }
}
