<?php

namespace App\Automation;

use App\Actions\MoveLeadToStage;
use App\Billing\PlanLimits;
use App\Digital\DigitalAccesses;
use App\Enums\Role;
use App\Enums\StageType;
use App\Mail\AgencyMailer;
use App\Mail\DigitalAccessReady;
use App\Mail\PaymentProofReceived;
use App\Models\DigitalAccess;
use App\Models\DigitalPayment;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\PaymentProof;
use App\Models\Stage;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaMessage;
use App\Payments\DigitalCheckout;
use App\Payments\PaymentInstructions;
use App\Push\Alerts;
use App\Shipping\ShippingQuote;
use App\Support\CurrentTenant;
use App\WhatsApp\RouteSelector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Moves a digital-product agency's leads through its pipeline (Pengaturan > Otomatisasi tahap): a confirmed purchase
 * waits for payment, a picture sent while waiting is flagged for a person, an unpaid purchase falls to "Tidak jadi
 * bayar" after N hours, and a buyer who did not pay writing again starts over. Payment is only ever confirmed by a
 * person ("Pembayaran diterima"), later by the payment gateway, never by the buyer or the AI. Every move goes through
 * MoveLeadToStage and is written to the lead's activity. Only for industry "digital"; must run inside the tenant.
 */
class DigitalStageAutomation
{
    public const GATEWAY_ACCESS_MESSAGE = "Halo {nama}, pembayaran {produk} sebesar {total} sudah kami terima lewat {cara}. Terima kasih 🙏\nAkses Anda (khusus untuk Anda, berlaku sampai {sampai}, maksimal {unduhan} kali unduh): {tautan}\nBuka dengan Chrome. Kalau ada kendala membuka, balas chat ini ya.";

    public const GATEWAY_NO_ACCESS_MESSAGE = "Halo {nama}, pembayaran {produk} sebesar {total} sudah kami terima lewat {cara}. Terima kasih 🙏\nAdmin segera mengirim akses Anda di chat ini.";

    private ?DigitalStages $stages = null;

    public function __construct(private CurrentTenant $current, private MoveLeadToStage $move, private RouteSelector $routes) {}

    public function applies(): bool
    {
        return DigitalStageAutomationSettings::appliesTo($this->current->get());
    }

    public function on(string $rule): bool
    {
        return $this->applies() && DigitalStageAutomationSettings::of($this->current->get())->enabled($rule);
    }

    public function stages(): DigitalStages
    {
        return $this->stages ??= new DigitalStages;
    }

    /** The buyer confirmed the purchase: it waits for payment. */
    public function purchaseRecorded(Lead $lead): ?string
    {
        return $this->on('purchase_recorded') ? $this->forward($lead, DigitalStages::PAYMENT, 'pembeli konfirmasi pembelian') : null;
    }

    /** The purchase form sent again by a buyer in "Tidak jadi bayar": back to "Lead baru", like a new chat (rule reopen). */
    public function reopenForPurchase(Lead $lead): void
    {
        $lead->loadMissing('stage');

        if ($this->applies() && $this->stages()->is($lead->stage, DigitalStages::UNPAID)) {
            $this->moveTo($lead, DigitalStages::NEW, 'pembeli yang tidak jadi bayar mengisi formulir pembelian lagi');
        }
    }

    public function inbound(Lead $lead, WaMessage $message): void
    {
        if (! $this->applies()) {
            return;
        }

        $lead->loadMissing('stage');

        if ($message->type === 'image' && $this->on('payment_proof') && $this->stages()->is($lead->stage, DigitalStages::PAYMENT) && $lead->paid_at === null) {
            $this->paymentProof($lead);

            return;
        }

        if ($this->on('reopen') && $this->stages()->is($lead->stage, DigitalStages::UNPAID)) {
            $this->moveTo($lead, DigitalStages::NEW, 'pembeli yang tidak jadi bayar mengirim chat baru');
        }
    }

    /**
     * A proof sent on the buyer's upload page (App\Digital\PaymentProofs, Prompt AK): flagged like a picture in the
     * chat, whatever the stage or the WhatsApp picture rule, since the buyer sent it on purpose. The lead stays unpaid.
     */
    public function proofUploaded(Lead $lead, PaymentProof $proof): void
    {
        $this->current->run($lead->tenant, fn () => $this->paymentProof($lead, 'Bukti transfer masuk lewat halaman unggah, perlu dicek', ['payment_proof_id' => $proof->getKey()], uploaded: true));
    }

    /** Flags the lead for a person to check; nothing here (or the AI) says the payment was received. */
    private function paymentProof(Lead $lead, string $body = 'Bukti transfer masuk, perlu dicek', ?array $meta = null, bool $uploaded = false): void
    {
        $first = $lead->payment_proof_at === null;
        $lead->forceFill(['payment_proof_at' => now()])->save();
        $lead->activities()->create(['type' => 'payment_proof', 'body' => $body] + array_filter(['meta' => $meta]));

        if (! $first) {
            return;
        }

        try {
            app(Alerts::class)->paymentProof($lead, $uploaded);
        } catch (Throwable $e) {
            report($e);
        }

        $tenant = $this->current->get();

        foreach ($this->staff($tenant, $lead) as $person) {
            try {
                Mail::to($person->email)->send(new PaymentProofReceived($tenant, $lead, 'agar pembelian pindah ke Lunas & akses terkirim', uploaded: $uploaded));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    public function canConfirmPayment(?Lead $lead): bool
    {
        return $lead !== null && $this->applies() && $lead->paid_at === null
            && ($lead->payment_proof_at !== null || $this->stages()->is($lead->stage, DigitalStages::PAYMENT));
    }

    /**
     * "Pembayaran diterima": a person checked the money. The lead is marked paid and moves to "Lunas & akses
     * terkirim"; a link typed here is kept on the lead. When the product has a file or a link, the buyer's own signed
     * access link (App\Digital\DigitalAccesses) is issued and sent by email and on WhatsApp, by default. A WhatsApp
     * that cannot go out (no number, chat window closed, failed) never stops the email; the reason is in the activity.
     * A lead already paid (the button pressed twice) gets nothing again.
     *
     * @return string what happened, for the person who pressed it
     */
    public function paymentReceived(Lead $lead, User $actor, ?string $accessLink = null, bool $send = true): string
    {
        $link = filled($accessLink) ? trim((string) $accessLink) : null;

        $moved = DB::transaction(function () use ($lead, $actor, $link) {
            // Read again under a lock: a second press (or a second admin) finds it paid and stops here.
            $fresh = Lead::query()->whereKey($lead->getKey())->lockForUpdate()->first();

            if ($fresh === null || $fresh->paid_at !== null) {
                return null;
            }

            $lead->forceFill(array_filter(['access_link' => $link]) + ['paid_at' => now(), 'payment_proof_at' => null])->save();
            $lead->activities()->create(['user_id' => $actor->getKey(), 'type' => 'payment_received', 'body' => 'Pembayaran dikonfirmasi diterima oleh '.$actor->name]);

            $target = $this->stages()->stage(DigitalStages::PAID);
            $lead->loadMissing('stage');

            if ($target === null || ! $this->before($lead->stage, $target)) {
                return false;
            }

            try {
                ($this->move)($lead, $target, $actor, $this->paidDetails($lead));
            } catch (ValidationException $e) {
                report($e);

                return false;
            }

            return true;
        });

        if ($moved === null) {
            return 'Pembayaran lead ini sudah dicatat diterima sebelumnya; akses tidak dikirim lagi.';
        }

        $note = $moved ? 'Pembayaran dicatat diterima dan lead pindah ke '.$this->stages()->stage(DigitalStages::PAID)?->name.'.' : 'Pembayaran dicatat diterima.';

        // The buyer's own signed link (App\Digital\DigitalAccesses), never the product's real link.
        $lead->refresh()->load('property');
        $access = app(DigitalAccesses::class)->issue($lead);

        if ($access === null) {
            return DigitalAccesses::hasTarget($lead) ? $note : $note.' Produk belum punya berkas atau tautan akses: isi di Katalog, lalu kirim akses dari lead.';
        }

        if (! $send) {
            return $note.' Tautan akses pembeli dibuat, belum dikirim.';
        }

        $why = app(DigitalAccesses::class)->sendNew($lead, $access, $actor);
        $mailed = $this->mailAccess($lead, $access);

        return $note.' '.match (true) {
            $why === null && $mailed => 'Tautan akses dikirim ke pembeli lewat WhatsApp dan email.',
            $why === null => 'Tautan akses dikirim ke pembeli lewat WhatsApp'.(filter_var((string) $lead->email, FILTER_VALIDATE_EMAIL) ? '; email gagal terkirim.' : ' (pembeli tanpa email).'),
            $mailed => 'Tautan akses dikirim ke email pembeli; WhatsApp belum terkirim ('.PaymentInstructions::whatsappWhy($why).').',
            default => "Tautan akses belum terkirim: {$why}. Kirim ulang dari lead.",
        };
    }

    /** The access by email, in the agency's name, with the days and downloads left. True when it went out. */
    private function mailAccess(Lead $lead, DigitalAccess $access): bool
    {
        if (! filter_var((string) $lead->email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        try {
            AgencyMailer::send($lead->email, new DigitalAccessReady($this->current->get() ?? $lead->tenant, $lead, DigitalAccesses::url($access),
                max(1, (int) ceil(now()->diffInDays($access->expires_at))), (int) $access->max_downloads), $lead);
        } catch (Throwable $e) {
            report($e);
            $lead->activities()->create(['type' => 'access_not_sent', 'body' => 'Tautan akses gagal dikirim ke email pembeli.', 'meta' => ['digital_access_id' => $access->getKey()]]);

            return false;
        }

        $lead->activities()->create(['type' => 'access_sent', 'body' => 'Tautan akses khusus pembeli dikirim ke email pembeli (berlaku sampai '.DigitalAccesses::date($access->expires_at).', '.$access->max_downloads.' kali unduh).',
            'meta' => ['digital_access_id' => $access->getKey()]]);

        return true;
    }

    /**
     * iPaymu said this invoice is paid (App\Payments\DigitalCheckout, after the signed callback was checked again with
     * iPaymu): the lead is marked paid, moves to "Lunas & akses terkirim", and the buyer gets a signed access link on
     * WhatsApp and by email. Runs once per invoice; a lead already paid only gets the note.
     */
    public function paidByGateway(DigitalPayment $payment): void
    {
        $lead = Lead::query()->with('property')->find($payment->lead_id);

        if ($lead === null) {
            return;
        }

        $way = 'iPaymu'.(filled($payment->channel) ? ' ('.$payment->channel.')' : '');
        $total = ShippingQuote::rupiah((int) $payment->amount);
        $already = $lead->paid_at !== null;

        DB::transaction(function () use ($lead, $payment, $way, $total, $already) {
            $lead->forceFill(['paid_at' => $lead->paid_at ?? now(), 'payment_proof_at' => null, 'payment_type' => $lead->payment_type ?: 'other'])->save();
            $lead->activities()->create(['type' => 'payment_received', 'body' => "Pembayaran {$total} diterima lewat {$way}".($already ? ' (lead sudah lunas sebelumnya, cek pembayaran ganda)' : ''),
                'meta' => ['digital_payment_id' => $payment->getKey(), 'trx_id' => $payment->trx_id, 'nominal' => (int) $payment->amount]]);

            $target = $this->stages()->stage(DigitalStages::PAID);
            $lead->loadMissing('stage');

            if ($already || $target === null || ! $this->before($lead->stage, $target)) {
                return;
            }

            try {
                ($this->move)($lead, $target, $this->staffActor($lead), $this->paidDetails($lead) + ['deal_value' => max(1, (int) $payment->amount)], 'pembayaran diterima lewat iPaymu');
            } catch (ValidationException $e) {
                report($e);
            }
        });

        if ($already) {
            return;
        }

        $this->sendGatewayAccess($lead->refresh(), $payment, $way, $total);
    }

    private function sendGatewayAccess(Lead $lead, DigitalPayment $payment, string $way, string $total): void
    {
        $access = app(DigitalAccesses::class)->issue($lead, $payment);
        $link = $access ? DigitalAccesses::url($access) : null;
        $text = strtr($link ? self::GATEWAY_ACCESS_MESSAGE : self::GATEWAY_NO_ACCESS_MESSAGE, [
            '{nama}' => $lead->name ?: 'Kak', '{produk}' => $lead->property?->name ?? 'produk', '{total}' => $total, '{cara}' => $way,
            '{tautan}' => (string) $link, '{sampai}' => $access ? DigitalAccesses::date($access->expires_at) : '', '{unduhan}' => (string) $access?->max_downloads,
        ]);
        $actor = $this->staffActor($lead);
        $why = $actor ? app(PaymentInstructions::class)->deliver($lead, $actor, $text, DigitalAccesses::ORIGIN) : 'tidak ada admin';

        $lead->activities()->create(['type' => $why === null && $link ? 'access_sent' : 'access_not_sent', 'body' => match (true) {
            $link === null => 'Produk belum punya berkas atau tautan akses (isi di katalog atau di lead): kirim akses manual dari lead.'.($why ? " Pesan lunas tidak terkirim ({$why})." : ''),
            $why !== null => "Tautan akses belum terkirim lewat WhatsApp ({$why}).",
            default => 'Tautan akses khusus pembeli dikirim lewat WhatsApp (berlaku sampai '.DigitalAccesses::date($access->expires_at).', '.$access->max_downloads.' kali unduh).',
        }]);

        if ($link === null) {
            try {
                app(Alerts::class)->accessNeeded($lead);
            } catch (Throwable $e) {
                report($e);
            }

            return;
        }

        if (filter_var((string) $lead->email, FILTER_VALIDATE_EMAIL)) {
            try {
                AgencyMailer::send($lead->email, new DigitalAccessReady($this->current->get(), $lead, $link, max(1, (int) ceil(now()->diffInDays($access->expires_at)))), $lead);
                $lead->activities()->create(['type' => 'access_sent', 'body' => 'Tautan akses dikirim ke email pembeli.']);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** @return array{no_payment: int} */
    public function runScheduled(Tenant $tenant): array
    {
        return $this->current->run($tenant, function () {
            $this->stages = null;
            $count = ['no_payment' => 0, 'reminded' => 0];

            if (! $this->applies() || PlanLimits::for($this->current->get())->readOnly()) {
                return $count;
            }

            // Pembayaran otomatis: one reminder before an iPaymu invoice expires.
            if (($admin = $this->staffActor(new Lead)) !== null) {
                $count['reminded'] = app(DigitalCheckout::class)->remind($this->current->get(), $admin);
            }

            if (! $this->on('no_payment')) {
                return $count;
            }

            $stage = $this->stages()->stage(DigitalStages::PAYMENT);
            $hours = DigitalStageAutomationSettings::of($this->current->get())->number('no_payment', 'hours');

            foreach ($stage ? Lead::query()->where('stage_id', $stage->getKey())->whereNull('payment_proof_at')->whereNull('paid_at')->get() : [] as $lead) {
                if ($lead->stageEnteredAt()->lte(now()->subHours($hours))
                    && $this->moveTo($lead, DigitalStages::UNPAID, "belum ada pembayaran {$hours} jam", $this->lostDetails('Pembayaran gagal'))) {
                    $count['no_payment']++;
                }
            }

            return $count;
        });
    }

    private function paidDetails(Lead $lead): array
    {
        $price = (int) ($lead->property?->price_from ?? 0) * max(1, (int) $lead->quantity);

        return [
            'unit' => $lead->unit ?: trim(($lead->property?->name ?? 'Pembelian').($lead->quantity > 1 ? ' x'.$lead->quantity : '')),
            'deal_value' => max(1, (int) ($lead->deal_value ?: $price)),
        ];
    }

    private function lostDetails(string $reason): array
    {
        return ['lost_reason_id' => LostReason::query()->whereRaw('lower(label) = ?', [mb_strtolower($reason)])->value('id')
            ?? LostReason::query()->create(['label' => $reason])->getKey()];
    }

    /** Moves only ahead in the pipeline: a lead already further along (or closed) stays put. */
    private function forward(Lead $lead, string $key, string $reason): ?string
    {
        $target = $this->stages()->stage($key);
        $lead->loadMissing('stage');

        if ($target === null || ! $this->before($lead->stage, $target)) {
            return null;
        }

        return $this->moveTo($lead, $key, $reason) ? $target->name : null;
    }

    private function before(?Stage $current, Stage $target): bool
    {
        return $current === null || ($current->isOpen() && ! $current->is($target) && ($target->type !== StageType::Open || $current->position < $target->position));
    }

    private function moveTo(Lead $lead, string $key, string $reason, array $details = []): bool
    {
        $target = $this->stages()->stage($key);
        $lead->loadMissing('stage');

        if ($target === null || $target->is($lead->stage) || $lead->stage?->type === StageType::Won) {
            return false;
        }

        try {
            ($this->move)($lead, $target, $this->staffActor($lead), $details, $reason);
        } catch (ValidationException $e) {
            report($e);

            return false;
        }

        $lead->setRelation('stage', $target);

        return true;
    }

    private function staffActor(Lead $lead): ?User
    {
        return $lead->owner ?? $this->current->get()?->activeUsers()->wherePivot('role', Role::Admin->value)->first();
    }

    private function staff(Tenant $tenant, Lead $lead)
    {
        return $tenant->activeUsers()->get()->filter(fn (User $u) => $u->getKey() === $lead->owner_id || $u->pivot->role === Role::Admin)->values();
    }
}
