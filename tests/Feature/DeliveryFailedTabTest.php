<?php

namespace Tests\Feature;

use App\Actions\ProvisionTenant;
use App\Automation\RetailStages;
use App\Enums\Role;
use App\Filament\Pages\Inbox;
use App\Filament\Resources\Shipments\Pages\ListShipments;
use App\Models\CarrierAccount;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\ParcelFollowUp;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaMessage;
use App\Shipping\Carriers\ShipmentStatus;
use App\Shipping\Shipments\DeliveryFailures;
use App\Shipping\Shipments\InboxShipping;
use App\Shipping\Shipments\ShippingSummary;
use App\Support\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Pengiriman > "Gagal dikirim" (Prompt V): parcels the courier could not deliver or is bringing back get their own
 * red tab, oldest failure first, out of "Perlu tindakan", with the buyer's phone, attempts, the courier's reason, the
 * automatic follow-up and CS's last note. Nothing on this page messages anyone without a person's click.
 */
class DeliveryFailedTabTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $shop;

    private User $admin;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->travelTo(Carbon::parse('2026-12-03 10:00', 'Asia/Jakarta'));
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
            'shipping_address' => 'Jl. Contoh No. 9', 'shipping_address_parts' => ['street' => 'Jl. Contoh No. 9', 'kecamatan' => 'Klojen', 'kota' => 'Kota Malang'],
        ]));
    }

    private function parcel(Lead $lead, array $attributes = []): Shipment
    {
        return $this->inShop(fn () => Shipment::query()->create($attributes + [
            'lead_id' => $lead->getKey(), 'provider' => 'everpro', 'client_order_no' => 'JL-T-'.++$this->n, 'state' => Shipment::SHIPPED,
            'awb' => 'JNE00'.$this->n.'1234', 'courier' => 'JNE REG', 'status' => ShipmentStatus::AWB_CREATED, 'label_path' => 'labels/x.pdf',
            'printed_at' => now()->subDays(5), 'is_cod' => true, 'cod_amount' => 250000,
        ]));
    }

    /** A parcel the courier failed to deliver first at $at (local time), and again $again hours later when given. */
    private function failed(string $name, string $at, array $attributes = [], ?int $again = null, ?User $owner = null): Shipment
    {
        $at = CarbonImmutable::parse($at, 'Asia/Jakarta');
        $events = [
            ['at' => $at->subDay()->toIso8601String(), 'code' => 'PICKED UP', 'status' => ShipmentStatus::PICKED_UP, 'description' => 'Diambil'],
            ['at' => $at->subHours(3)->toIso8601String(), 'code' => 'ON DELIVERY', 'status' => ShipmentStatus::OUT_FOR_DELIVERY, 'description' => 'Diantar'],
            ['at' => $at->toIso8601String(), 'code' => 'DELIVERY FAILED', 'status' => ShipmentStatus::DELIVERY_FAILED, 'description' => 'PENERIMA TIDAK DI TEMPAT'],
        ];

        if ($again !== null) {
            $events[] = ['at' => $at->addHours($again - 3)->toIso8601String(), 'code' => 'ON DELIVERY', 'status' => ShipmentStatus::OUT_FOR_DELIVERY, 'description' => 'Diantar ulang'];
            $events[] = ['at' => $at->addHours($again)->toIso8601String(), 'code' => 'DELIVERY FAILED', 'status' => ShipmentStatus::DELIVERY_FAILED, 'description' => 'RUMAH KOSONG'];
        }

        return $this->parcel($this->lead($name, $owner), $attributes + ['status' => ShipmentStatus::DELIVERY_FAILED, 'tracked_at' => now(), 'events' => $events]);
    }

    private function ids(string $tab): array
    {
        return $this->inShop(fn () => Shipment::query()->tab($tab)->orderBy('id')->pluck('id')->all());
    }

    public function test_the_tab_holds_failed_and_returning_parcels_not_final_and_perlu_tindakan_no_longer_does(): void
    {
        $failed = $this->failed('Gagal Antar', '2026-12-01 14:00');
        $returning = $this->failed('Sedang Retur', '2026-11-30 14:00', ['status' => ShipmentStatus::RETURNING]);
        $returned = $this->failed('Sudah Retur', '2026-11-29 14:00', ['status' => ShipmentStatus::RETURNED, 'final_at' => now()]);
        $finalFailed = $this->failed('Final', '2026-11-29 14:00', ['final_at' => now()]);
        $refused = $this->parcel($this->lead('Resi Gagal'), ['state' => Shipment::FAILED, 'awb' => null, 'status' => null]);
        $pickup = $this->parcel($this->lead('Gagal Jemput'), ['status' => ShipmentStatus::PICKUP_FAILED]);
        $delivered = $this->parcel($this->lead('Diterima'), ['status' => ShipmentStatus::DELIVERED, 'final_at' => now()]);

        // Prompt BC: a return in transit has its own card (Retur dalam perjalanan), a return back home too, and a
        // refused resi is "Perlu resi / gagal buat resi"; Perlu tindakan keeps only what no card describes.
        $this->assertSame([$failed->id], $this->ids('delivery_failed'));
        $this->assertSame([$returning->id], $this->ids('returning'));
        $this->assertSame([$returned->id], $this->ids('returned'));
        $this->assertSame([$refused->id], $this->ids('needs_awb'));
        $this->assertSame([$finalFailed->id], $this->ids('action'), 'No parcel is counted in both tabs.');
        $this->assertSame([], array_intersect($this->ids('delivery_failed'), $this->ids('action')));
        $this->assertSame([$pickup->id], $this->ids('pickup_failed'));
        $this->assertNotContains($delivered->id, $this->ids('delivery_failed'));

        $tabs = Livewire::test(ListShipments::class)->instance()->getTabs();
        $keys = array_keys($tabs);
        $this->assertSame(array_search('transit', $keys, true) + 1, array_search('delivery_failed', $keys, true), 'Right after Dalam perjalanan.');
        $this->assertSame('Gagal antar', $tabs['delivery_failed']->getLabel());
        $this->assertEquals(1, $tabs['delivery_failed']->getBadge());
        $this->assertSame('danger', $tabs['delivery_failed']->getBadgeColor());
    }

    public function test_the_summary_daily_report_and_warnings_still_count_failed_deliveries_once(): void
    {
        $this->failed('Gagal Antar', '2026-12-01 14:00');
        $this->failed('Sedang Retur', '2026-11-30 14:00', ['status' => ShipmentStatus::RETURNING]);
        $this->parcel($this->lead('Gagal Jemput'), ['status' => ShipmentStatus::PICKUP_FAILED]);

        $n = $this->inShop(fn () => app(ShippingSummary::class)->numbers(CarbonImmutable::now()->subDay(), CarbonImmutable::now()));
        $this->assertSame(3, $n['action'], 'scopeActionNeeded keeps counting both failure tabs, each parcel once.');
        $this->assertSame(3, $this->inShop(fn () => Shipment::query()->actionNeeded()->count()));
    }

    public function test_the_oldest_failure_comes_first_with_attempts_reason_and_days(): void
    {
        $recent = $this->failed('Baru Gagal', '2026-12-03 08:00');
        $old = $this->failed('Lama Gagal', '2026-11-30 09:00', [], 24);
        $middle = $this->failed('Tengah', '2026-12-01 09:00');

        $this->assertSame('2026-11-30 09:00', $this->inShop(fn () => $old->fresh()->delivery_failed_at->timezone('Asia/Jakarta')->format('Y-m-d H:i')),
            'From the first failure, not the latest attempt.');
        $this->assertSame(2, $this->inShop(fn () => $old->fresh()->deliveryAttempts()));
        $this->assertSame(1, $this->inShop(fn () => $recent->fresh()->deliveryAttempts()));
        $this->assertSame('RUMAH KOSONG', $this->inShop(fn () => $old->fresh()->deliveryFailedReason()));

        Livewire::test(ListShipments::class)->set('activeTab', 'delivery_failed')
            ->assertCanSeeTableRecords([$old, $middle, $recent], inOrder: true)
            ->assertSee('30 Nov 2026 09:00')->assertSee('3 hari')->assertSee('hari ini')->assertSee('2x')
            ->assertSee('RUMAH KOSONG')->assertSee($old->lead->phone)->assertSee('Buka chat')
            ->assertSee('COD Rp250.000')->assertSee('Mati')->assertSee('Belum ada');
    }

    public function test_the_failure_time_survives_a_new_attempt_and_leaves_once_delivered(): void
    {
        $shipment = $this->failed('Antar Ulang', '2026-12-01 10:00');

        $this->inShop(fn () => $shipment->forceFill(['status' => ShipmentStatus::OUT_FOR_DELIVERY, 'events' => array_merge((array) $shipment->events, [
            ['at' => '2026-12-02T09:00:00+07:00', 'code' => 'ON DELIVERY', 'status' => ShipmentStatus::OUT_FOR_DELIVERY, 'description' => 'Diantar ulang'],
        ])])->save());
        $this->assertSame([], $this->ids('delivery_failed'), 'Out for delivery again: on its way.');

        $this->inShop(fn () => $shipment->fresh()->forceFill(['status' => ShipmentStatus::DELIVERY_FAILED, 'events' => array_merge((array) $shipment->fresh()->events, [
            ['at' => '2026-12-02T15:00:00+07:00', 'code' => 'DELIVERY FAILED', 'status' => ShipmentStatus::DELIVERY_FAILED, 'description' => 'TOLAK'],
        ])])->save());
        $this->assertSame('2026-12-01 10:00', $this->inShop(fn () => $shipment->fresh()->delivery_failed_at->timezone('Asia/Jakarta')->format('Y-m-d H:i')));

        $this->inShop(fn () => $shipment->fresh()->forceFill(['status' => ShipmentStatus::DELIVERED, 'final_at' => now()])->save());
        $this->assertSame([], $this->ids('delivery_failed'));
        $this->assertNull($this->inShop(fn () => $shipment->fresh()->delivery_failed_at));
    }

    public function test_old_parcels_get_their_failure_time_back_from_the_events(): void
    {
        $fromEvents = $this->failed('Dari Kejadian', '2026-11-28 13:00');
        $noEvents = $this->parcel($this->lead('Tanpa Kejadian'), ['status' => ShipmentStatus::RETURNING, 'events' => []]);
        $trackedAt = '2026-11-29 08:00:00';
        DB::table('shipments')->whereIn('id', [$fromEvents->id, $noEvents->id])->update(['delivery_failed_at' => null, 'tracked_at' => $trackedAt]);

        $this->assertSame(2, Shipment::backfillDeliveryFailedAt());
        $this->assertSame('2026-11-28 13:00', $this->inShop(fn () => $fromEvents->fresh()->delivery_failed_at->timezone('Asia/Jakarta')->format('Y-m-d H:i')));
        $this->assertSame($trackedAt, (string) DB::table('shipments')->where('id', $noEvents->id)->value('delivery_failed_at'), 'No events: when it was last tracked.');
        $this->assertSame(0, Shipment::backfillDeliveryFailedAt(), 'Runs once.');
    }

    public function test_recording_a_follow_up_saves_the_note_and_cause_and_sends_nothing(): void
    {
        $shipment = $this->failed('Menolak', '2026-12-01 14:00');

        Livewire::test(ListShipments::class)->set('activeTab', 'delivery_failed')
            ->assertTableActionVisible('openChat', $shipment)
            ->assertTableActionVisible('copyCourier', $shipment)
            ->callTableAction('recordFollowUp', $shipment, ['outcome' => 'refused', 'cause' => null, 'note' => 'Pembeli bilang tidak pesan'])
            ->assertHasNoTableActionErrors()->assertNotified('Tindak lanjut dicatat');

        $fresh = $this->inShop(fn () => $shipment->fresh());
        $this->assertSame('refused', $fresh->cs_outcome);
        $this->assertSame(Shipment::CAUSE_BUYER, $fresh->return_cause, 'Pembeli menolak suggests the buyer as the cause.');
        $this->assertSame($this->admin->id, $fresh->return_cause_by);
        $this->assertSame('Pembeli menolak · Kesalahan pembeli: Pembeli bilang tidak pesan', DeliveryFailures::lastNote($fresh));
        $this->assertTrue($this->inShop(fn () => LeadActivity::query()->where('lead_id', $shipment->lead_id)->where('type', 'delivery_follow_up')->exists()));

        // An explicit cause wins over the suggestion; a courier fault is kept as such.
        Livewire::test(ListShipments::class)->set('activeTab', 'delivery_failed')
            ->callTableAction('recordFollowUp', $shipment, ['outcome' => 'redeliver', 'cause' => Shipment::CAUSE_COURIER, 'note' => null]);
        $this->assertSame(Shipment::CAUSE_COURIER, $this->inShop(fn () => $shipment->fresh()->return_cause));

        Livewire::test(ListShipments::class)->set('activeTab', 'delivery_failed')->mountTableAction('copyCourier', $shipment)->assertHasNoTableActionErrors();
        $text = $this->inShop(fn () => DeliveryFailures::courierText(Shipment::query()->with('lead')->whereKey($shipment->id)->get(), 'Asia/Jakarta'));
        $this->assertSame(implode("\n", [
            'Resi: '.$shipment->awb.' (JNE REG)', 'Penerima: Menolak', 'No. HP: '.$shipment->lead->phone, 'Alamat: Jl. Contoh No. 9, Klojen, Kota Malang',
            'COD: Rp250.000', 'Gagal antar sejak: 01 Des 2026 (1x percobaan)', 'Alasan kurir: PENERIMA TIDAK DI TEMPAT', 'Tindak lanjut: Antar ulang diminta · Kesalahan kurir',
        ]), $text);

        $this->assertSame(0, $this->inShop(fn () => WaMessage::query()->count()), 'No message from this page.');
        Http::assertNothingSent();
    }

    public function test_a_returned_parcel_can_get_its_cause_recorded_from_retur_sudah_kembali(): void
    {
        $returned = $this->failed('Retur', '2026-11-29 14:00', ['status' => ShipmentStatus::RETURNED, 'final_at' => now()]);

        Livewire::test(ListShipments::class)->set('activeTab', 'returned')
            ->assertTableActionHidden('copyCourier', $returned)
            ->callTableAction('recordFollowUp', $returned, ['outcome' => 'address_updated']);

        $this->assertSame(Shipment::CAUSE_ADDRESS, $this->inShop(fn () => $returned->fresh()->return_cause));
    }

    public function test_the_follow_up_column_reads_the_automatic_follow_up(): void
    {
        $shipment = $this->failed('Follow Up', '2026-12-01 14:00');
        $this->inShop(fn () => ParcelFollowUp::query()->create(['shipment_id' => $shipment->id, 'lead_id' => $shipment->lead_id, 'status' => ShipmentStatus::DELIVERY_FAILED,
            'failed_at' => now(), 'cycle' => 1, 'sent_count' => 2, 'state' => ParcelFollowUp::STOPPED, 'stop_reason' => 'pembeli membalas']));

        $this->assertSame('Berhenti: pembeli membalas (2 pesan)', $this->inShop(fn () => DeliveryFailures::followUpStatus($shipment->fresh())));
        Livewire::test(ListShipments::class)->set('activeTab', 'delivery_failed')->assertSee('Berhenti: pembeli membalas');
    }

    public function test_an_agent_sees_only_their_own_failed_deliveries(): void
    {
        $agent = $this->member($this->shop, Role::Agent);
        $mine = $this->failed('Punya Agen', '2026-12-01 10:00', [], null, $agent);
        $other = $this->failed('Punya Admin', '2026-12-01 11:00');

        $this->actingInTenant($agent, $this->shop);
        Livewire::test(ListShipments::class)->set('activeTab', 'delivery_failed')
            ->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$other]);
    }

    public function test_the_inbox_shows_nothing_for_failed_deliveries(): void
    {
        // Prompt AQ: failed deliveries are handled only in Pengiriman (tab Gagal dikirim); the Inbox is as before Prompt V.
        $failed = $this->failed('Gagal Kirim', '2026-12-01 14:00');
        $returning = $this->failed('Retur Jalan', '2026-12-01 15:00', ['status' => ShipmentStatus::RETURNING]);

        $marks = $this->inShop(fn () => InboxShipping::closings(collect([$failed->lead, $returning->lead])));
        $this->assertSame([], $marks);
        $this->assertSame(0, InboxShipping::pickupFailedCount($marks));

        foreach ([$failed, $returning] as $shipment) {
            $html = Livewire::test(Inbox::class, ['leadId' => $shipment->lead_id])->html();
            foreach (['Gagal kirim', 'gagal kirim', 'Gagal dikirim', 'Buka tab Gagal dikirim', 'class="wa-fail"', 'class="wa-failline"', 'class="wa-ok"', 'PENERIMA TIDAK DI TEMPAT'] as $gone) {
                $this->assertStringNotContainsString($gone, $html, $shipment->lead->name.': '.$gone);
            }
        }

        // They still appear in Pengiriman: Gagal antar, and Retur dalam perjalanan (Prompt BC).
        Livewire::test(ListShipments::class)->set('activeTab', 'delivery_failed')->assertCanSeeTableRecords([$failed]);
        Livewire::test(ListShipments::class)->set('activeTab', 'returning')->assertCanSeeTableRecords([$returning]);
    }
}
