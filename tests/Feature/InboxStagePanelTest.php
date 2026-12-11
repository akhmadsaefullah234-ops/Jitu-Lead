<?php

namespace Tests\Feature;

use App\Actions\ProvisionTenant;
use App\Automation\RetailStages;
use App\Enums\Role;
use App\Filament\Pages\Inbox;
use App\Models\CarrierAccount;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LostReason;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaConversation;
use App\Shipping\Carriers\ShipmentStatus;
use App\Support\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Prompt BB part 1: the stage chip in the Inbox chat header opens a panel of the agency's stages, and a pick moves the
 * lead with the Pipeline's own moveLead: the same dialog for stages that need details, the same policy and tenant
 * scope, and the chat stays open with its draft.
 */
class InboxStagePanelTest extends TestCase
{
    use RefreshDatabase;

    private function chat(Tenant $tenant, Lead $lead, User $user): Testable
    {
        app(CurrentTenant::class)->run($tenant, fn () => WaConversation::query()->firstOrCreate(['lead_id' => $lead->getKey()], ['phone' => $lead->phone]));
        $this->actingInTenant($user, $tenant);

        return Livewire::withQueryParams(['lead' => $lead->getKey()])->test(Inbox::class);
    }

    public function test_the_chip_opens_a_closed_panel_of_every_stage_in_pipeline_order_with_the_current_one_marked(): void
    {
        $tenant = $this->makeTenant();
        $lead = $this->makeLead($tenant, ['name' => 'Bu Sari']);
        $page = $this->chat($tenant, $lead, $this->adminOf($tenant));

        $choices = $page->viewData('stageChoices');
        $this->assertSame(['Lead baru', 'Dihubungi', 'Terkualifikasi', 'Jadwal survei', 'Sudah survei', 'Negosiasi', 'Booking', 'Closing', 'Gugur'], array_column($choices, 'name'));
        $this->assertSame(['Lead baru'], array_column(array_filter($choices, fn ($c) => $c['current']), 'name'));

        $html = $page->html();
        $this->assertStringContainsString('class="wa-chip wa-chip-btn"', $html);
        $this->assertMatchesRegularExpression('/class="wa-stage-pop" id="wa-stage-pop" x-show="open" x-cloak/', $html, 'the panel is closed until the chip is pressed');
        $this->assertMatchesRegularExpression('/data-n="1"\s+aria-current="true"\s+disabled/', $html);
        $this->assertStringContainsString('x-on:keydown.window', $html);
    }

    public function test_the_quick_row_by_the_reply_box_opens_the_same_stage_panel_and_keeps_aksi_lain(): void
    {
        $tenant = $this->makeTenant();
        $lead = $this->makeLead($tenant, ['name' => 'Bu Sari']);
        $html = $this->chat($tenant, $lead, $this->adminOf($tenant))->html();

        $this->assertStringContainsString('class="wa-quick" aria-label="Aksi cepat"', $html);
        $this->assertStringContainsString("\$dispatch('jl-stage-open')", $html, 'Tahap opens the chip panel, the one way to move a lead here');
        $this->assertStringContainsString('x-on:jl-stage-open.window="open = true"', $html);
        $this->assertStringContainsString('label="Aksi lain"', file_get_contents(resource_path('views/filament/pages/inbox.blade.php')));
    }

    public function test_a_pick_moves_the_lead_like_the_pipeline_and_keeps_the_chat_and_draft(): void
    {
        $tenant = $this->makeTenant();
        $lead = $this->makeLead($tenant, ['name' => 'Bu Sari']);
        $page = $this->chat($tenant, $lead, $this->adminOf($tenant));

        $page->set('draft', 'Baik Bu, saya cek dulu')
            ->call('moveLead', $lead->getKey(), $this->stage($tenant, 'Dihubungi')->getKey(), null)
            ->assertNotified('Bu Sari dipindah ke Dihubungi')
            ->assertSet('leadId', $lead->getKey())
            ->assertSet('draft', 'Baik Bu, saya cek dulu');

        $lead->refresh();
        $this->assertSame('Dihubungi', $lead->stage->name);
        $this->assertSame('Gali kebutuhan: tipe, lokasi, budget, cara bayar', $lead->next_action, 'the stage default action, as on the board');
        $this->assertSame('stage_changed', LeadActivity::query()->withoutGlobalScopes()->where('lead_id', $lead->getKey())->latest('id')->value('type'));
        $this->assertSame(['Dihubungi'], array_column(array_filter($page->viewData('stageChoices'), fn ($c) => $c['current']), 'name'));
    }

    public function test_a_stage_that_needs_details_asks_in_the_same_dialog(): void
    {
        $tenant = $this->makeTenant();
        $lead = $this->makeLead($tenant);
        $reason = app(CurrentTenant::class)->run($tenant, fn () => LostReason::query()->firstOrCreate(['label' => 'Budget tidak cukup']));
        $page = $this->chat($tenant, $lead, $this->adminOf($tenant));

        $page->call('moveLead', $lead->getKey(), $this->stage($tenant, 'Gugur')->getKey(), null)
            ->assertActionMounted('move')
            ->callMountedAction()
            ->assertHasFormErrors(['lost_reason_id' => 'required']);
        $this->assertSame('Lead baru', $lead->fresh()->stage->name, 'nothing moves without the reason');

        $page->fillForm(['lost_reason_id' => $reason->getKey()])->callMountedAction()->assertHasNoFormErrors()
            ->assertNotified()->assertSet('leadId', $lead->getKey());

        $this->assertSame('Gugur', $lead->fresh()->stage->name);
        $this->assertSame($reason->getKey(), $lead->fresh()->lost_reason_id);
    }

    public function test_a_refused_move_says_why_and_changes_nothing(): void
    {
        $tenant = $this->makeTenant();
        $lead = $this->makeLead($tenant);
        $page = $this->chat($tenant, $lead, $this->adminOf($tenant));

        // A survey with a date already past: the rules of MoveLeadToStage still apply in the dialog.
        $page->call('moveLead', $lead->getKey(), $this->stage($tenant, 'Jadwal survei')->getKey(), null)
            ->assertActionMounted('move')
            ->fillForm(['survey_at' => now()->subDay()->format('Y-m-d H:i'), 'survey_location' => 'Unit contoh'])
            ->callMountedAction();

        $this->assertSame('Lead baru', $lead->fresh()->stage->name);
    }

    public function test_a_sales_agent_moves_only_their_own_leads(): void
    {
        $tenant = $this->makeTenant();
        $rina = $this->member($tenant, Role::Agent);
        $dimas = $this->member($tenant, Role::Agent);
        $mine = $this->makeLead($tenant, ['name' => 'Milik Rina', 'owner_id' => $rina->getKey()]);
        $theirs = $this->makeLead($tenant, ['name' => 'Milik Dimas', 'owner_id' => $dimas->getKey()]);

        $page = $this->chat($tenant, $mine, $rina);
        $this->assertNotEmpty($page->viewData('stageChoices'));
        $page->call('moveLead', $mine->getKey(), $this->stage($tenant, 'Dihubungi')->getKey(), null)->assertNotified('Milik Rina dipindah ke Dihubungi');

        $page->call('moveLead', $theirs->getKey(), $this->stage($tenant, 'Dihubungi')->getKey(), null)->assertNotFound();
        $this->assertSame('Lead baru', $theirs->fresh()->stage->name);

        // Opening someone else's chat shows nothing, so no panel either.
        $other = $this->chat($tenant, $theirs, $rina);
        $this->assertNull($other->viewData('conversation'));
        $this->assertSame([], $other->viewData('stageChoices'));
    }

    public function test_another_agencys_lead_or_stage_cannot_be_used(): void
    {
        $ours = $this->makeTenant('griya-prima');
        $theirs = $this->makeTenant('rumah-lain');
        $lead = $this->makeLead($ours);
        $foreign = $this->makeLead($theirs, ['name' => 'Lead Lain']);
        $page = $this->chat($ours, $lead, $this->adminOf($ours));

        $page->call('moveLead', $foreign->getKey(), $this->stage($ours, 'Dihubungi')->getKey(), null)->assertNotFound();
        $this->chat($ours, $lead, $this->adminOf($ours))->call('moveLead', $lead->getKey(), $this->stage($theirs, 'Dihubungi')->getKey(), null)->assertNotFound();

        $this->assertSame('Lead baru', $lead->fresh()->stage->name);
        $this->assertSame('Lead baru', app(CurrentTenant::class)->run($theirs, fn () => $foreign->fresh()->stage->name));
    }

    public function test_a_shop_with_dikemas_and_dikirim_gets_the_same_two_choices_as_the_board(): void
    {
        $shop = app(ProvisionTenant::class)('Quicker Sport', 'quicker-sport', User::factory()->create(), 'retail');
        $in = fn (callable $fn) => app(CurrentTenant::class)->run($shop, $fn);
        $in(fn () => CarrierAccount::query()->create(['provider' => 'everpro', 'sandbox' => true, 'credentials' => ['client_key' => 'k', 'client_secret' => 's'], 'settings' => []]));
        $packing = (int) $in(fn () => (new RetailStages)->stage(RetailStages::SHIPPING)->getKey());
        $lead = $in(fn () => Lead::create(['name' => 'Rina', 'phone' => '081234567001', 'stage_id' => $packing, 'owner_id' => $this->adminOf($shop)->getKey(), 'payment_type' => 'cod', 'courier' => 'JNE REG']));
        $parcel = $in(fn () => Shipment::query()->create([
            'lead_id' => $lead->getKey(), 'provider' => 'everpro', 'client_order_no' => 'JL-T-1', 'state' => Shipment::SHIPPED,
            'awb' => '6329732600177801', 'courier' => 'JNE REG', 'status' => ShipmentStatus::AWB_CREATED, 'is_cod' => true, 'label_path' => 'labels/x.pdf',
        ]));

        $page = $this->chat($shop, $lead, $this->adminOf($shop));
        $choices = collect($page->viewData('stageChoices'));
        $this->assertSame(['packed', 'sent'], $choices->where('stage', $packing)->pluck('part')->all());
        $this->assertSame('Dikemas', $choices->firstWhere('current', true)['name']);

        // Dikirim marks the label printed, exactly like dragging the card on the board; the stage stays.
        $page->call('moveLead', $lead->getKey(), $packing, 'sent');
        $this->assertNotNull($in(fn () => $parcel->fresh()->printed_at));
        $this->assertSame($packing, (int) $in(fn () => $lead->fresh()->stage_id));
        $this->assertSame('Dikirim', collect($page->viewData('stageChoices'))->firstWhere('current', true)['name']);
    }
}
