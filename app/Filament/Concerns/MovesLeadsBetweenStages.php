<?php

namespace App\Filament\Concerns;

use App\Actions\MoveLeadToStage;
use App\Enums\StageRequirement;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Models\Lead;
use App\Models\LostReason;
use App\Models\Shipment;
use App\Models\Stage;
use App\Shipping\Shipments\PackingState;
use App\Support\CurrentTenant;
use App\Support\Industry;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Moving a lead to another stage, shared by the Pipeline board and the Inbox stage panel (Prompt BB), so both run
 * the same rules: App\Actions\MoveLeadToStage, the stage's required details in the "move" dialog, the lead policy,
 * and the Dikemas / Dikirim columns of the shipping stage.
 */
trait MovesLeadsBetweenStages
{
    /** The stage shown as Dikemas and Dikirim, when the agency has it on (Pengaturan Pipeline). */
    public function splitStageId(): ?int
    {
        return PackingState::splitEnabled(app(CurrentTenant::class)->get()) ? PackingState::stageId() : null;
    }

    /**
     * The board's columns as choices for one lead, in pipeline order: the shipping stage as Dikemas and Dikirim when
     * split, and the lead's own place marked.
     *
     * @return list<array{stage: int, part: ?string, name: string, current: bool}>
     */
    public function stageChoices(Lead $lead): array
    {
        $split = $this->splitStageId();
        $packed = $split !== null && (int) $lead->stage_id === $split ? PackingState::forLeads(collect([$lead]))[$lead->getKey()]->packed() : null;
        $choices = [];

        foreach (Stage::query()->orderBy('position')->get() as $stage) {
            $own = (int) $lead->stage_id === (int) $stage->getKey();

            if ($stage->getKey() !== $split) {
                $choices[] = ['stage' => (int) $stage->getKey(), 'part' => null, 'name' => $stage->name, 'current' => $own];

                continue;
            }

            $choices[] = ['stage' => (int) $stage->getKey(), 'part' => 'packed', 'name' => 'Dikemas', 'current' => $own && $packed === true];
            $choices[] = ['stage' => (int) $stage->getKey(), 'part' => 'sent', 'name' => 'Dikirim', 'current' => $own && $packed === false];
        }

        return $choices;
    }

    public function moveLead(int $leadId, int $stageId, ?string $part = null): void
    {
        $lead = $this->findLead($leadId);
        $stage = Stage::query()->findOrFail($stageId);

        if ($stage->is($lead->stage)) {
            if ($part !== null && $stage->getKey() === $this->splitStageId()) {
                $this->markPrinted($lead, $part === 'sent');
            }

            return;
        }

        if ($stage->requirement !== null) {
            $this->mountAction('move', ['lead' => $leadId, 'stage' => $stageId]);

            return;
        }

        $this->moveTo($lead, $stage, []);
    }

    public function moveAction(): Action
    {
        return Action::make('move')
            ->label('Pindah tahap')
            ->modalHeading(fn (array $arguments) => 'Pindahkan '.($this->findLead($arguments['lead'])->name))
            ->modalSubmitActionLabel('Pindahkan')
            ->fillForm(fn (array $arguments) => [
                'stage_id' => $arguments['stage'] ?? $this->findLead($arguments['lead'])->stage_id,
                'survey_location' => $this->findLead($arguments['lead'])->property?->name,
                'deal_value' => $this->findLead($arguments['lead'])->deal_value ?? $this->findLead($arguments['lead'])->budget_max,
                'unit' => $this->findLead($arguments['lead'])->unit,
            ])
            ->schema([
                Select::make('stage_id')
                    ->label('Tahap')
                    ->options(fn () => Stage::query()->orderBy('position')->pluck('name', 'id'))
                    ->required()
                    ->live(),
                DateTimePicker::make('survey_at')
                    ->label('Jadwal '.mb_strtolower(Industry::t('visit')))
                    ->seconds(false)
                    ->minDate(now())
                    ->required()
                    ->visible(fn (Get $get) => $this->requirementOf($get('stage_id')) === StageRequirement::Survey),
                TextInput::make('survey_location')
                    ->label('Lokasi '.mb_strtolower(Industry::t('visit')))
                    ->required()
                    ->maxLength(200)
                    ->visible(fn (Get $get) => $this->requirementOf($get('stage_id')) === StageRequirement::Survey),
                TextInput::make('unit')
                    ->label(Industry::t('deal_item'))
                    ->placeholder(Industry::t('deal_item_hint'))
                    ->required()
                    ->maxLength(120)
                    ->visible(fn (Get $get) => $this->requirementOf($get('stage_id')) === StageRequirement::Booking),
                TextInput::make('deal_value')
                    ->label('Nilai transaksi')
                    ->prefix('Rp')
                    ->numeric()
                    ->minValue(1)
                    ->required()
                    ->visible(fn (Get $get) => $this->requirementOf($get('stage_id')) === StageRequirement::Booking),
                Select::make('lost_reason_id')
                    ->label('Alasan gugur')
                    ->options(fn () => LostReason::query()->orderBy('label')->pluck('label', 'id'))
                    ->required()
                    ->visible(fn (Get $get) => $this->requirementOf($get('stage_id')) === StageRequirement::LostReason),
            ])
            ->action(function (array $data, array $arguments) {
                $this->moveTo(
                    $this->findLead($arguments['lead']),
                    Stage::query()->findOrFail($data['stage_id']),
                    $data,
                );
            });
    }

    private function moveTo(Lead $lead, Stage $stage, array $details): void
    {
        try {
            app(MoveLeadToStage::class)($lead, $stage, auth()->user(), $details);
        } catch (ValidationException $e) {
            Notification::make()->danger()->title('Lead belum bisa dipindah')->body(collect($e->errors())->flatten()->join(' '))->send();

            return;
        }

        Notification::make()
            ->success()
            ->title("{$lead->name} dipindah ke {$stage->name}")
            ->body($lead->next_action ? 'Aksi berikutnya diisi otomatis: '.$lead->next_action : null)
            ->send();
    }

    /** Dikemas -> Dikirim marks the label printed (like "Tandai sudah dicetak"); back again unmarks it. */
    private function markPrinted(Lead $lead, bool $printed): void
    {
        $state = PackingState::of($lead, Shipment::query()->where('lead_id', $lead->getKey())->where('state', '!=', Shipment::CANCELLED)->latest('id')->first());

        if ($state->packed() === ! $printed) {
            return;
        }

        if ($state->shipment === null || ! $state->shipment->printable()) {
            Notification::make()->warning()->title($printed ? 'Belum bisa ditandai dicetak' : 'Tanda cetak tidak bisa dibatalkan')
                ->body($printed ? 'Lead ini belum punya resi'.($state->reason ? ' ('.$state->reason.')' : '').'. Buat resi dulu.' : 'Resi ini tidak dicetak dari JITU LEAD.')->send();

            return;
        }

        if (! $printed && $state->phase !== PackingState::PRINTED) {
            Notification::make()->warning()->title('Paket sudah diambil kurir')->body('Status kurir: '.$state->courierStatus().'. Tanda cetak tidak dibatalkan.')->send();

            return;
        }

        ShipmentResource::mark(collect([$state->shipment]), $printed);
    }

    /** Only a lead the user may see (tenant, and a sales agent's own leads) and may update. */
    private function findLead(int $id): Lead
    {
        $lead = LeadResource::getEloquentQuery()->with('stage')->findOrFail($id);

        Gate::authorize('update', $lead);

        return $lead;
    }

    private function requirementOf(mixed $stageId): ?StageRequirement
    {
        return filled($stageId) ? Stage::query()->find($stageId)?->requirement : null;
    }
}
