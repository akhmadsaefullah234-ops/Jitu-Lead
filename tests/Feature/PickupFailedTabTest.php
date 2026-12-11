<?php

namespace Tests\Feature;

use App\Actions\ProvisionTenant;
use App\Automation\RetailStages;
use App\Enums\Role;
use App\Filament\Resources\Shipments\Pages\ListShipments;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Models\CarrierAccount;
use App\Models\Lead;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Shipping\Carriers\ShipmentStatus;
use App\Shipping\Shipments\InboxShipping;
use App\Shipping\Shipments\ShippingSummary;
use App\Support\CurrentTenant;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Pengiriman > "Gagal dijemput" (Prompt P): parcels the courier did not collect get their own red tab, oldest
 * failure first, out of "Perlu tindakan", with a list of resi to paste to the courier. Summaries keep counting them.
 */
class PickupFailedTabTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $shop;

    private User $admin;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-28 10:00', 'Asia/Jakarta'));
        $this->admin = User::factory()->create();
        $this->shop = app(ProvisionTenant::class)('Quicker Sport', 'quicker-sport', $this->admin, 'retail');
        $this->inShop(fn () => CarrierAccount::query()->create(['provider' => 'everpro', 'sandbox' => true, 'credentials' => ['client_key' => 'k', 'client_secret' => 's'], 'settings' => []]));
        $this->actingInTenant($this->admin, $this->shop);
    }

    private function inShop(callable $fn): mixed
    {
        return app(CurrentTenant::class)->run($this->shop, $fn);
    }

    private function lead(string $name, ?User $owner = null): Lead
    {
        return $this->inShop(fn () => Lead::create([
            'name' => $name, 'phone' => '0812'.str_pad((string) ++$this->n, 8, '0', STR_PAD_LEFT), 'stage_id' => (new RetailStages)->stage(RetailStages::SHIPPING)->getKey(),
            'owner_id' => ($owner ?? $this->admin)->getKey(), 'payment_type' => 'cod',
            'shipping_address' => 'Jl. Rahasia No. 9, Kota Malang', 'shipping_address_parts' => ['street' => 'Jl. Rahasia No. 9', 'kota' => 'Kota Malang'],
        ]));
    }

    private function parcel(Lead $lead, array $attributes = []): Shipment
    {
        return $this->inShop(fn () => Shipment::query()->create($attributes + [
            'lead_id' => $lead->getKey(), 'provider' => 'everpro', 'client_order_no' => 'JL-T-'.++$this->n, 'state' => Shipment::SHIPPED,
            'awb' => 'JNE00'.$this->n.'1234', 'courier' => 'JNE REG', 'status' => ShipmentStatus::AWB_CREATED, 'label_path' => 'labels/x.pdf',
        ]));
    }

    /** A parcel whose courier failed to collect it at $at (local time), after its resi was made. */
    private function failed(string $name, string $at, array $attributes = [], ?User $owner = null): Shipment
    {
        $at = CarbonImmutable::parse($at, 'Asia/Jakarta');

        return $this->parcel($this->lead($name, $owner), $attributes + [
            'status' => ShipmentStatus::PICKUP_FAILED, 'status_reason' => null, 'tracked_at' => now(), 'events' => [
                ['at' => $at->subHours(3)->toIso8601String(), 'code' => 'AWB', 'status' => ShipmentStatus::AWB_CREATED, 'description' => 'Resi terbit'],
                ['at' => $at->toIso8601String(), 'code' => 'FAILED TO PICKUP', 'status' => ShipmentStatus::PICKUP_FAILED, 'description' => 'SHIPMENT NOT READY'],
            ],
        ]);
    }

    private function ids(string $tab): array
    {
        return $this->inShop(fn () => Shipment::query()->tab($tab)->orderBy('id')->pluck('id')->all());
    }

    public function test_the_tab_holds_active_failed_pickups_printed_or_not_and_perlu_tindakan_no_longer_does(): void
    {
        $unprinted = $this->failed('Belum Cetak', '2026-11-27 14:00');
        $printed = $this->failed('Sudah Cetak', '2026-11-27 15:00', ['printed_at' => now()]);
        $final = $this->failed('Sudah Final', '2026-11-26 15:00', ['final_at' => now()]);
        $cancelled = $this->failed('Dibatalkan', '2026-11-26 15:00', ['state' => Shipment::CANCELLED]);
        $delivery = $this->parcel($this->lead('Gagal Antar'), ['status' => ShipmentStatus::DELIVERY_FAILED]);
        $returning = $this->parcel($this->lead('Retur'), ['status' => ShipmentStatus::RETURNING]);
        $refused = $this->parcel($this->lead('Resi Gagal'), ['state' => Shipment::FAILED, 'awb' => null, 'status' => null]);
        $label = $this->parcel($this->lead('Label Gagal'), ['label_path' => null, 'label_failed_at' => now()]);
        $this->parcel($this->lead('Menunggu Jemput'));

        $this->assertSame([$unprinted->id, $printed->id], $this->ids('pickup_failed'));
        $this->assertSame([$final->id, $label->id], $this->ids('action'), 'Problems without a card of their own stay in Perlu tindakan.');
        $this->assertSame([$refused->id], $this->ids('needs_awb'), 'A refused resi is "Perlu resi / gagal buat resi" (Prompt BC).');
        $this->assertSame([$delivery->id], $this->ids('delivery_failed'), 'Failed deliveries have their own tab (Prompt V).');
        $this->assertSame([$returning->id], $this->ids('returning'), 'Returns in transit too (Prompt BC).');
        $this->assertNotContains($final->id, $this->ids('pickup_failed'));
        $this->assertNotContains($cancelled->id, $this->ids('pickup_failed'));
        $this->assertSame([], array_intersect($this->ids('pickup_failed'), $this->ids('printed')));
        $this->assertSame([], array_intersect($this->ids('pickup_failed'), $this->ids('unprinted')));

        $tabs = Livewire::test(ListShipments::class)->instance()->getTabs();
        $keys = array_keys($tabs);
        $this->assertSame(array_search('printed', $keys, true) + 1, array_search('pickup_failed', $keys, true), 'Right after Sudah dicetak.');
        $this->assertSame('Gagal dijemput', $tabs['pickup_failed']->getLabel());
        $this->assertEquals(2, $tabs['pickup_failed']->getBadge());
        $this->assertSame('danger', $tabs['pickup_failed']->getBadgeColor());
        $this->assertEquals(2, $tabs['action']->getBadge());
    }

    public function test_the_oldest_failure_comes_first_counted_from_the_start_of_the_current_failure(): void
    {
        $recent = $this->failed('Baru Gagal', '2026-11-28 08:00');
        $old = $this->failed('Lama Gagal', '2026-11-25 09:00');
        // Failed on the 24th, was booked for pickup again, then failed again on the 27th: it counts from the 27th.
        $again = $this->parcel($this->lead('Gagal Lagi'), ['status' => ShipmentStatus::PICKUP_FAILED, 'events' => [
            ['at' => '2026-11-24T09:00:00+07:00', 'code' => 'FAILED TO PICKUP', 'status' => ShipmentStatus::PICKUP_FAILED, 'description' => 'TOKO TUTUP'],
            ['at' => '2026-11-25T09:00:00+07:00', 'code' => 'WAITING FOR PICK UP', 'status' => ShipmentStatus::AWB_CREATED, 'description' => 'Menunggu dijemput'],
            ['at' => '2026-11-27T11:00:00+07:00', 'code' => 'FAILED TO PICKUP', 'status' => ShipmentStatus::PICKUP_FAILED, 'description' => 'SHIPMENT NOT READY'],
            ['at' => '2026-11-27T12:00:00+07:00', 'code' => null, 'status' => null, 'description' => 'Catatan kurir'],
            ['at' => '2026-11-28T09:00:00+07:00', 'code' => 'FAILED TO PICKUP', 'status' => ShipmentStatus::PICKUP_FAILED, 'description' => 'SHIPMENT NOT READY'],
        ], 'tracked_at' => now()]);

        $this->assertSame('2026-11-27 11:00', $this->inShop(fn () => $again->fresh()->pickup_failed_at->timezone('Asia/Jakarta')->format('Y-m-d H:i')),
            'The first failure since the status was last something else, not the last tracking.');

        Livewire::test(ListShipments::class)->set('activeTab', 'pickup_failed')
            ->assertCanSeeTableRecords([$old, $again, $recent], inOrder: true)
            ->assertSee('25 Nov 2026 09:00')->assertSee('3 hari')->assertSee('hari ini')
            ->assertSee('SHIPMENT NOT READY');
    }

    public function test_the_reason_is_the_status_reason_else_the_event_text(): void
    {
        $withReason = $this->failed('Ada Alasan', '2026-11-27 14:00', ['status_reason' => 'Toko tutup saat kurir datang']);
        $withEvent = $this->failed('Dari Kejadian', '2026-11-27 15:00');

        $this->assertSame('Toko tutup saat kurir datang', $this->inShop(fn () => $withReason->fresh()->pickupFailedReason()));
        $this->assertSame('SHIPMENT NOT READY', $this->inShop(fn () => $withEvent->fresh()->pickupFailedReason()));
    }

    public function test_a_parcel_leaves_the_tab_once_its_status_changes_or_it_is_cancelled(): void
    {
        $collected = $this->failed('Diambil', '2026-11-27 14:00');
        $rebooked = $this->failed('Dijadwal Ulang', '2026-11-27 15:00');
        $cancelled = $this->failed('Batal', '2026-11-27 16:00');
        $kept = $this->failed('Masih Gagal', '2026-11-27 17:00');

        $this->inShop(function () use ($collected, $rebooked, $cancelled) {
            $collected->forceFill(['status' => ShipmentStatus::PICKED_UP])->save();
            $rebooked->forceFill(['status' => ShipmentStatus::AWB_CREATED])->save();
            $cancelled->forceFill(['state' => Shipment::CANCELLED, 'status' => ShipmentStatus::CANCELLED, 'final_at' => now()])->save();
        });

        $this->assertSame([$kept->id], $this->ids('pickup_failed'));
        $this->assertNull($this->inShop(fn () => $collected->fresh()->pickup_failed_at));
        $this->assertContains($rebooked->id, $this->ids('unprinted'), 'Booked for pickup again: back to waiting.');
    }

    public function test_the_failure_time_is_kept_while_new_tracking_repeats_the_failure(): void
    {
        $shipment = $this->failed('Tetap', '2026-11-26 10:00');

        $this->inShop(function () use ($shipment) {
            $shipment->forceFill(['tracked_at' => now(), 'events' => array_merge((array) $shipment->events, [
                ['at' => '2026-11-28T09:00:00+07:00', 'code' => 'FAILED TO PICKUP', 'status' => ShipmentStatus::PICKUP_FAILED, 'description' => 'SHIPMENT NOT READY'],
            ])])->save();
        });

        $this->assertSame('2026-11-26 10:00', $this->inShop(fn () => $shipment->fresh()->pickup_failed_at->timezone('Asia/Jakarta')->format('Y-m-d H:i')));
    }

    public function test_the_list_of_resi_is_grouped_by_courier_without_phone_or_address_and_follows_the_filter(): void
    {
        $a = $this->failed('Andi Jemput', '2026-11-26 10:00');
        $b = $this->failed('Bela Jemput', '2026-11-27 10:00', ['courier' => 'SiCepat REG']);
        $c = $this->failed('Caca Jemput', '2026-11-25 10:00');
        $phone = $this->inShop(fn () => $a->lead->phone);

        $text = $this->inShop(fn () => ShipmentResource::awbList(Shipment::query()->with('lead')->tab('pickup_failed')->get(), 'Asia/Jakarta'));
        $this->assertSame(implode("\n", [
            'JNE REG (2 paket)',
            $c->awb.' · JNE REG · Caca Jemput · gagal 25 Nov 2026',
            $a->awb.' · JNE REG · Andi Jemput · gagal 26 Nov 2026',
            '',
            'SiCepat REG (1 paket)',
            $b->awb.' · SiCepat REG · Bela Jemput · gagal 27 Nov 2026',
        ]), $text);

        Livewire::test(ListShipments::class)->set('activeTab', 'pickup_failed')
            ->mountAction('copyAwbs')->assertSee($a->awb)->assertSee($b->awb)->assertSee('Salin');
        // The page's Penerima block shows phone and address (Prompt BB); the copied list itself never does.
        $copied = $this->inShop(fn () => ShipmentResource::awbListData(Shipment::query()->with('lead')->tab('pickup_failed')->get())['text']);
        $this->assertStringNotContainsString($phone, $copied);
        $this->assertStringNotContainsString('Jl. Rahasia', $copied);

        Livewire::test(ListShipments::class)->set('activeTab', 'pickup_failed')->filterTable('courier', 'SiCepat REG')
            ->mountAction('copyAwbs')->assertSee($b->awb)->assertDontSee($a->awb)->assertDontSee($c->awb);

        Livewire::test(ListShipments::class)->set('activeTab', 'pickup_failed')
            ->assertTableBulkActionVisible('copyAwbsSelected')
            ->set('selectedTableRecords', [(string) $a->getKey()])
            ->mountAction(TestAction::make('copyAwbsSelected')->table()->bulk())->assertActionMounted(TestAction::make('copyAwbsSelected')->table()->bulk());

        // The selected parcels' modal body (bulk modals are not rendered in this test's HTML).
        $html = $this->inShop(fn () => view('filament.shipments.awb-list', ShipmentResource::awbListData(Shipment::query()->with('lead')->whereKey($a->id)->get()))->render());
        $this->assertStringContainsString('1 paket', $html);
        $this->assertStringContainsString($a->awb.' · JNE REG · Andi Jemput · gagal 26 Nov 2026', $html);
        $this->assertStringNotContainsString($c->awb, $html);
        $this->assertStringNotContainsString($phone, $html);
    }

    public function test_an_agent_copies_only_the_failed_pickups_of_their_own_leads(): void
    {
        $agent = $this->member($this->shop, Role::Agent);
        $mine = $this->failed('Punya Agen', '2026-11-26 10:00', [], $agent);
        $other = $this->failed('Punya Admin', '2026-11-26 11:00');

        $this->actingInTenant($agent, $this->shop);
        Livewire::test(ListShipments::class)->set('activeTab', 'pickup_failed')
            ->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$other])
            ->mountAction('copyAwbs')->assertSee($mine->awb)->assertDontSee($other->awb);
    }

    public function test_the_copy_button_shows_only_on_this_tab_and_the_empty_text_is_its_own(): void
    {
        Livewire::test(ListShipments::class)->set('activeTab', 'pickup_failed')
            ->assertActionVisible('copyAwbs')->assertSee('Tidak ada paket yang gagal dijemput.');

        Livewire::test(ListShipments::class)->set('activeTab', 'action')
            ->assertActionHidden('copyAwbs')->assertDontSee('Tidak ada paket yang gagal dijemput.');
    }

    public function test_unprinted_failed_pickups_can_be_printed_here_and_stay_after_printing(): void
    {
        $unprinted = $this->failed('Belum Cetak', '2026-11-27 14:00');
        $printed = $this->failed('Sudah Cetak', '2026-11-27 15:00', ['printed_at' => now()]);
        $this->parcel($this->lead('Antre Cetak'));

        $page = Livewire::test(ListShipments::class)->set('activeTab', 'pickup_failed');
        $page->assertTableActionVisible('print', $unprinted)->assertTableActionVisible('markPrinted', $unprinted)
            ->assertActionHasLabel('printAll', 'Cetak semua yang belum dicetak (1)');

        $page->callTableAction('markPrinted', $unprinted);

        $this->assertSame([$unprinted->id, $printed->id], $this->ids('pickup_failed'), 'Printed, still waiting for a new pickup.');
        Livewire::test(ListShipments::class)->set('activeTab', 'pickup_failed')->assertActionHasLabel('printAll', 'Cetak semua yang belum dicetak (0)');
        Livewire::test(ListShipments::class)->set('activeTab', 'unprinted')->assertActionHasLabel('printAll', 'Cetak semua yang belum dicetak (1)');
    }

    public function test_the_summary_daily_report_and_inbox_mark_still_count_failed_pickups(): void
    {
        $failed = $this->failed('Gagal Jemput', '2026-11-27 14:00');
        $this->parcel($this->lead('Gagal Antar'), ['status' => ShipmentStatus::DELIVERY_FAILED]);

        $n = $this->inShop(fn () => app(ShippingSummary::class)->numbers(CarbonImmutable::now()->subDay(), CarbonImmutable::now()));
        $this->assertSame(2, $n['action'], 'Failed pickup + failed delivery, as before.');

        $marks = $this->inShop(fn () => app(InboxShipping::class)->closings(Lead::query()->whereKey($failed->lead_id)->get()));
        $this->assertSame(InboxShipping::PICKUP_FAILED, $marks[$failed->lead_id]['kind'] ?? null);
    }

    public function test_the_inbox_link_opens_the_tab(): void
    {
        $this->assertStringContainsString('tab=pickup_failed', ShipmentResource::getUrl('index', ['tab' => 'pickup_failed']));
        Livewire::withQueryParams(['tab' => 'pickup_failed'])->test(ListShipments::class)->assertSet('activeTab', 'pickup_failed');
    }

    public function test_pickup_failed_since_reads_the_events(): void
    {
        $this->assertNull(Shipment::pickupFailedSince([]));
        $this->assertNull(Shipment::pickupFailedSince([['at' => '2026-11-27T10:00:00+07:00', 'status' => ShipmentStatus::AWB_CREATED]]));
        $this->assertSame('2026-11-27 03:00:00', Shipment::pickupFailedSince([
            ['at' => '2026-11-27T12:00:00+07:00', 'status' => ShipmentStatus::PICKUP_FAILED],
            ['at' => '2026-11-27T10:00:00+07:00', 'status' => ShipmentStatus::PICKUP_FAILED],
            ['at' => '2026-11-26T10:00:00+07:00', 'status' => ShipmentStatus::AWB_CREATED],
        ])->utc()->format('Y-m-d H:i:s'), 'Sorted by time, not by position.');
    }
}
