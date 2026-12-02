<?php

namespace App\Http\Controllers\Public;

use App\Digital\DigitalAccesses;
use App\Digital\PaymentProofs;
use App\Models\PaymentProofLink;
use App\Payments\PaymentInstructions;
use App\Payments\PaymentSettings;
use App\Shipping\ShippingQuote;
use App\Support\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * The buyer's upload page for the transfer proof (/bukti/{token}, signed, App\Digital\PaymentProofs): no login, made
 * for a phone. It shows the product, the total with its unique code and the active accounts, and takes one picture or
 * PDF (at most 5 MB) with an optional note. A paid purchase shows "Pembayaran sudah diterima" and the access page.
 * No session or cookie: after a send the page redirects to itself with ?terkirim=1 (outside the signature).
 */
class PaymentProofController
{
    private const SENT = 'terkirim';

    public function show(string $token, Request $request, CurrentTenant $current): Response
    {
        $link = $this->find($token, $request);

        if ($link instanceof Response) {
            return $link;
        }

        return $current->run($link->tenant, fn () => $this->page($link, sent: $request->boolean(self::SENT)));
    }

    public function store(string $token, Request $request, CurrentTenant $current): Response
    {
        $link = $this->find($token, $request);

        if ($link instanceof Response) {
            return $link;
        }

        return $current->run($link->tenant, function () use ($link, $request) {
            if ($link->lead->paid_at !== null) {
                return $this->page($link);
            }

            // A bot filling every field: answered like a send, nothing kept.
            if (filled($request->input('website'))) {
                return redirect()->to(PaymentProofs::url($link).'&'.self::SENT.'=1', 303);
            }

            if (($full = PaymentProofs::full($link)) !== null) {
                return $this->page($link, errors: [$full], status: 422);
            }

            $validator = Validator::make($request->all(), [
                'bukti' => ['required', 'file', 'max:'.PaymentProofs::MAX_KB, 'mimes:jpg,jpeg,png,webp,pdf'],
                'catatan' => ['nullable', 'string', 'max:500'],
            ], [
                'bukti.required' => 'Pilih foto atau PDF bukti transfer dulu.',
                'bukti.file' => 'Berkas gagal terunggah. Coba lagi.',
                'bukti.uploaded' => 'Berkas gagal terunggah. Ukuran maksimal 5 MB.',
                'bukti.max' => 'Ukuran berkas maksimal 5 MB.',
                'bukti.mimes' => 'Kirim foto (JPG, PNG, WebP) atau PDF.',
                'catatan.max' => 'Catatan maksimal 500 karakter.',
            ]);

            if ($validator->fails()) {
                return $this->page($link, errors: $validator->errors()->all(), status: 422);
            }

            $file = $request->file('bukti');
            $mime = PaymentProofs::realType($file);

            if ($mime === null) {
                return $this->page($link, errors: ['Berkas ini bukan foto atau PDF yang bisa dibuka. Kirim foto (JPG, PNG, WebP) atau PDF bukti transfer.'], status: 422);
            }

            app(PaymentProofs::class)->store($link, $file, $mime, $request->input('catatan'), $request->ip());

            return redirect()->to(PaymentProofs::url($link).'&'.self::SENT.'=1', 303);
        });
    }

    private function page(PaymentProofLink $link, bool $sent = false, array $errors = [], int $status = 200): Response
    {
        $lead = $link->lead->loadMissing('property');
        $tenant = $link->tenant;
        $access = $lead->paid_at !== null ? app(DigitalAccesses::class)->active($lead) : null;
        $waiting = PaymentProofs::waiting($lead);

        return response()->view('public.payment-proof', [
            'tenant' => $tenant, 'lead' => $lead, 'product' => PaymentInstructions::productName($lead) ?: 'produk',
            'amount' => $lead->payment_amount !== null ? ShippingQuote::rupiah((int) $lead->payment_amount) : null, 'code' => $lead->payment_unique_code,
            'due' => $lead->payment_due_at !== null ? PaymentInstructions::when($lead->payment_due_at, $tenant) : null,
            'accounts' => $lead->paid_at === null ? PaymentSettings::of($tenant)->accounts()->map->line()->values()->all() : [],
            'paid' => $lead->paid_at !== null, 'accessUrl' => $access ? DigitalAccesses::url($access) : null,
            'waiting' => $waiting->count(), 'checking' => $waiting->isNotEmpty() && $lead->payment_proof_at !== null,
            'full' => PaymentProofs::full($link), 'sent' => $sent && $waiting->isNotEmpty(), 'problems' => $errors,
            'action' => PaymentProofs::url($link), 'maxWaiting' => PaymentProofs::MAX_WAITING,
        ], $status)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex');
    }

    /** The link, or the page to answer with: 403 for a wrong signature, 410 for an expired one, 404 for no such token. */
    private function find(string $token, Request $request): PaymentProofLink|Response
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{40}$/', $token) === 1, 404);

        if (! URL::hasCorrectSignature($request, ignoreQuery: [self::SENT])) {
            abort(403, 'Tautan tidak sah.');
        }

        $link = PaymentProofLink::query()->withoutGlobalScopes()
            ->with(['tenant', 'lead' => fn ($q) => $q->withoutGlobalScopes()])->where('token', $token)->firstOrFail();

        abort_if($link->lead === null || $link->tenant === null, 404);

        if (! URL::signatureHasNotExpired($request) || $link->expired()) {
            // A buyer who already paid still finds the way to the access, even late.
            return $link->lead->paid_at !== null ? app(CurrentTenant::class)->run($link->tenant, fn () => $this->page($link))
                : response()->view('public.payment-proof-expired', ['tenant' => $link->tenant], 410)->header('Cache-Control', 'no-store');
        }

        return $link;
    }
}
