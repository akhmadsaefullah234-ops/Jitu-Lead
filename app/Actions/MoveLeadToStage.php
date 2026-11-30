<?php

namespace App\Actions;

use App\Automation\RetailStages;
use App\Billing\PlanLimits;
use App\Digital\DigitalAccesses;
use App\Enums\StageRequirement;
use App\Leads\ChatShippingDetails;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\Stage;
use App\Models\User;
use App\Shipping\Shipments\AutoShipments;
use App\Store\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Moves a lead to another pipeline stage, enforcing the stage's required
 * details and filling the next action from the stage defaults (PRD F3).
 */
class MoveLeadToStage
{
    /**
     * @param  array{survey_at?: mixed, survey_location?: string, unit?: string, deal_value?: int|string, lost_reason_id?: int|string}  $details
     * @param  ?string  $auto  Why the app moved the lead by itself (App\Automation\StageAutomation); null for a person's move.
     */
    public function __invoke(Lead $lead, Stage $stage, ?User $actor, array $details = [], ?string $auto = null): Lead
    {
        if (PlanLimits::current()?->readOnly()) {
            throw ValidationException::withMessages(['stage' => 'Langganan hanya-baca, lead tidak bisa dipindah. Perpanjang paket di Profil agensi > Langganan.']);
        }

        if ((int) $stage->tenant_id !== (int) $lead->tenant_id) {
            throw ValidationException::withMessages(['stage' => 'Tahap tidak ditemukan.']);
        }

        if ($stage->is($lead->stage)) {
            return $lead;
        }

        $changes = $this->requiredDetails($lead, $stage, $details);

        $moved = DB::transaction(function () use ($lead, $stage, $actor, $changes, $auto) {
            $from = $lead->stage;

            $lead->fill($changes);
            $lead->stage()->associate($stage);
            $lead->stage_entered_at = now();

            if (! $stage->isOpen() && $stage->default_action === null) {
                $lead->next_action = null;
                $lead->next_action_due_at = null;
            } else {
                $lead->next_action = $stage->default_action;
                $lead->next_action_due_at = $this->dueAt($lead, $stage);
            }

            $lead->save();

            $lead->activities()->create([
                'user_id' => $auto === null ? $actor?->getKey() : null,
                'type' => 'stage_changed',
                'body' => $auto === null ? "Pindah dari {$from?->name} ke {$stage->name}" : "Pindah otomatis dari {$from?->name} ke {$stage->name}: {$auto}",
                'meta' => ['from' => $from?->getKey(), 'to' => $stage->getKey()] + ($auto === null ? [] : ['auto' => $auto]) + $changes,
            ]);

            return $lead;
        });

        // A shop order going out to be packed: its address is read from the chat when the lead lacks it.
        try {
            app(ChatShippingDetails::class)->enteringShipping($moved);
        } catch (Throwable $e) {
            report($e);
        }

        // A digital purchase moved to Refund: the buyer's access links stop working.
        try {
            app(DigitalAccesses::class)->stageEntered($moved);
        } catch (Throwable $e) {
            report($e);
        }

        // A shop order moved to Batal: its counted stock comes back, or waits for the parcel to return (App\Store\Stock).
        try {
            if ($moved->tenant?->industry()->key === 'retail' && (new RetailStages)->is($stage, RetailStages::CANCELLED)) {
                app(Stock::class)->cancelled($moved, $actor);
            }
        } catch (Throwable $e) {
            report($e);
        }

        // "Resi otomatis": scheduled when the lead entered the trigger stage with nothing missing.
        try {
            app(AutoShipments::class)->entered($moved);
        } catch (Throwable $e) {
            report($e);
        }

        return $moved;
    }

    private function requiredDetails(Lead $lead, Stage $stage, array $details): array
    {
        return match ($stage->requirement) {
            StageRequirement::Survey => self::survey($details),
            StageRequirement::Booking => $this->booking($lead, $details),
            StageRequirement::LostReason => $this->lostReason($details),
            null => [],
        };
    }

    /**
     * The survey details a lead needs, checked: a date and time after now, and a location.
     *
     * @return array{survey_at: CarbonImmutable, survey_location: string}
     *
     * @throws ValidationException
     */
    public static function survey(array $details): array
    {
        $at = filled($details['survey_at'] ?? null) ? CarbonImmutable::parse($details['survey_at']) : null;
        $location = trim((string) ($details['survey_location'] ?? ''));

        $errors = [];
        if ($at === null) {
            $errors['survey_at'] = 'Isi tanggal dan jam survei.';
        } elseif ($at->isPast()) {
            $errors['survey_at'] = 'Jadwal survei harus setelah sekarang.';
        }
        if ($location === '') {
            $errors['survey_location'] = 'Isi lokasi survei.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return ['survey_at' => $at, 'survey_location' => $location];
    }

    /**
     * A new date, time or place for the survey of a lead already waiting for it: the one planned survey is changed,
     * never doubled, with the same checks as entering the stage, and the H-1 confirmation follows the new date.
     *
     * @throws ValidationException
     */
    public function reschedule(Lead $lead, array $details, ?User $actor, ?string $auto = null): Lead
    {
        if (PlanLimits::current()?->readOnly()) {
            throw ValidationException::withMessages(['stage' => 'Langganan hanya-baca, lead tidak bisa diubah. Perpanjang paket di Profil agensi > Langganan.']);
        }

        $changes = self::survey($details);
        $stage = $lead->stage;

        if ($stage?->requirement !== StageRequirement::Survey) {
            throw ValidationException::withMessages(['stage' => 'Lead belum ada di tahap survei.']);
        }

        $before = $lead->survey_at;
        $lead->fill($changes);

        if (! $lead->isDirty(['survey_at', 'survey_location'])) {
            return $lead;
        }

        $lead->next_action = $stage->default_action ?? $lead->next_action;
        $lead->next_action_due_at = $this->dueAt($lead, $stage);
        $lead->save();

        $lead->activities()->create([
            'user_id' => $auto === null ? $actor?->getKey() : null,
            'type' => 'survey_changed',
            'body' => 'Jadwal survei diubah'.($before ? ' dari '.$before->format('j M Y H:i') : '').' ke '.$lead->survey_at->format('j M Y H:i').' di '.$lead->survey_location.($auto ? ": {$auto}" : ''),
            'meta' => ['survey_at' => $lead->survey_at->toIso8601String(), 'survey_location' => $lead->survey_location] + ($auto === null ? [] : ['auto' => $auto]),
        ]);

        return $lead;
    }

    private function booking(Lead $lead, array $details): array
    {
        $unit = trim((string) ($details['unit'] ?? $lead->unit ?? ''));
        $value = (int) ($details['deal_value'] ?? $lead->deal_value ?? 0);

        $errors = [];
        if ($unit === '') {
            $errors['unit'] = 'Isi unit yang dibooking.';
        }
        if ($value <= 0) {
            $errors['deal_value'] = 'Isi nilai transaksi.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return ['unit' => $unit, 'deal_value' => $value];
    }

    private function lostReason(array $details): array
    {
        $reasonId = $details['lost_reason_id'] ?? null;

        if (! filled($reasonId) || ! LostReason::query()->whereKey($reasonId)->exists()) {
            throw ValidationException::withMessages(['lost_reason_id' => 'Pilih alasan gugur.']);
        }

        return ['lost_reason_id' => (int) $reasonId];
    }

    private function dueAt(Lead $lead, Stage $stage): ?CarbonImmutable
    {
        if ($stage->requirement === StageRequirement::Survey && $lead->survey_at !== null) {
            // Confirm the day before the visit, or now if the visit is under a day away.
            return CarbonImmutable::parse($lead->survey_at)->subDay()->max(now());
        }

        return $stage->default_due_hours === null ? null : now()->toImmutable()->addHours($stage->default_due_hours);
    }
}
