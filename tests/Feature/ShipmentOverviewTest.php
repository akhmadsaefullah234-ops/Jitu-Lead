<?php

namespace Tests\Feature;

use App\Actions\ProvisionTenant;
use App\Automation\RetailStages;
use App\Enums\Role;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Shipments\Pages\ListShipments;
use App\Filament\Resources\Shipments\ShipmentResource;
use App\Filament\Widgets\Dashboard\ActionList;
use App\Models\CarrierAccount;
use App\Models\Lead;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Shipping\Carriers\ShipmentStatus;
use App\Shipping\Shipments\HandoverSheet;
use App\Shipping\Shipments\ShippingTasks;
use App\Support\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Pengiriman page refresh (Prompt BB): period picker, status cards and short tabs that filter the table, Kendala
 * pengiriman on Gagal antar, Perlu ditindak (page and Dasbor), downloads and the red menu number. Every count and
 * list follows the viewer's access and the agency.
 */
class ShipmentOverviewTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $shop;

    private User $admin;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->travelTo(Carbon::parse('2026-12-11 10:00', 'Asia/Jakarta'));
        $this->admin = User::factory()->create();
        $this->shop = app(ProvisionTenant::class)('Quicker Sport', 'quicker-sport', $this->admin, 'retail');
        $this->inShop(fn () => CarrierAccount::query()->create(['provider' => 'everpro', 'sandbox' => true, 'credentials' => ['client_key' => 'k', 'client_secret' => 's'], 'settings' => []]));
        $this->actingInTenant($this->admin, $this->shop);
    }

    private function inShop(callable $fn, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->run($tenant ?? $this->shop, $fn);
    }

    private function parcel(string $name, array $attributes = [], ?User $owner = null, ?Tenant $tenant = null): Shipment
    {
        $tenant ??= $this->shop;

        return $this->inShop(function () use ($name, $attributes, $owner) {
            $lead = Lead::create([
                'name' => $name, 'phone' => '0812'.str_pad((string) ++$this->n, 8, '0', STR_PAD_LEFT), 'stage_id' => (new RetailStages)->stage(RetailStages::SHIPPING)->getKey(),
                'owner_id' => ($owner ?? $this->admin)->getKey(), 'payment_type' => 'cod', 'shipping_address' => 'Jl. Contoh No. '.$this->n,
            ]);

            $createdAt = $attributes['created_at'] ?? null;
            unset($attributes['created_at']);

            return tap(Shipment::query()->create($attributes + [
                'lead_id' => $lead->getKey(), 'provider' => 'everpro', 'client_order_no' => 'JL-T-'.++$this->n, 'state' => Shipment::SHIPPED,
                'awb' => 'JNE00'.$this->n.'1234', 'courier' => 'JNE REG', 'status' => ShipmentStatus::AWB_CREATED, 'label_path' => 'labels/x.pdf',
                'is_cod' => true, 'cod_amount' => 250000, 'weight_grams' => 900,
            ]), fn (Shipment $s) => $createdAt ? $s->forceFill(['created_at' => $createdAt])->save() : null);
        }, $tenant);
    }

    public function test_cards_count_the_period_and_filter_the_table(): void
    {
        $unprinted = $this->parcel('Belum Cetak');
        $printed = $this->parcel('Sudah Cetak', ['printed_at' => now()]);
        $pickup = $this->parcel('Gagal Jemput', ['status' => ShipmentStatus::PICKUP_FAILED, 'printed_at' => now()]);
        $out = $this->parcel('Diantar', ['status' => ShipmentStatus::OUT_FOR_DELIVERY]);
        $delivered = $this->parcel('Terkirim', ['status' => ShipmentStatus::DELIVERED, 'final_at' => now()]);
        $returning = $this->parcel('Retur', ['status' => ShipmentStatus::RETURNING]);
        $old = $this->parcel('Lama', ['created_at' => now()->subDays(45)]);

        $page = Livewire::test(ListShipments::class);
        $counts = $page->instance()->counts();
        $this->assertSame('30d', $page->get('periode'));
        $this->assertSame(6, $counts['all'], 'The parcel from 45 days ago is outside "30 hari terakhir".');
        $this->assertSame([1, 1, 1, 1, 1, 1], [$counts['unprinted'], $counts['printed'], $counts['pickup_failed'], $counts['out_for_delivery'], $counts['done'], $counts['returns']]);
        $this->assertSame([6, 5, 1], [$counts['all'], $counts['ongoing'], $counts['finished']]);
        $page->assertSee('Perlu resi / gagal buat resi')->assertSee('Diantar ke penerima')->assertSee('Berlangsung');

        $page->set('activeTab', 'pickup_failed')->assertCanSeeTableRecords([$pickup])->assertCanNotSeeTableRecords([$unprinted, $printed, $out]);
        $page->set('activeTab', 'returns')->assertCanSeeTableRecords([$returning])->assertCanNotSeeTableRecords([$delivered]);
        $page->set('activeTab', 'finished')->assertCanSeeTableRecords([$delivered])->assertCanNotSeeTableRecords([$returning]);
        $page->set('activeTab', 'all')->assertCanNotSeeTableRecords([$old])
            ->set('periode', 'all')->assertCanSeeTableRecords([$old, $unprinted]);
        $this->assertSame(7, $page->instance()->counts()['all']);
    }

    public function test_search_finds_resi_order_number_phone_and_name_and_filters_show_as_chips(): void
    {
        $a = $this->parcel('Budi Santoso', ['provider_order_no' => 'TRD2026120001']);
        $b = $this->parcel('Sari Wulandari', ['courier' => 'SiCepat REG', 'printed_at' => now()]);
        $phone = $this->inShop(fn () => $b->lead->phone);

        $page = Livewire::test(ListShipments::class)->set('activeTab', 'all');
        $page->searchTable('TRD2026120001')->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b]);
        $page->searchTable($b->awb)->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a]);
        $page->searchTable($a->client_order_no)->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b]);
        $page->searchTable($phone)->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a]);
        $page->searchTable('sari')->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a]);

        Livewire::test(ListShipments::class)->set('activeTab', 'all')->filterTable('printed', false)
            ->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b])->assertSee('Label: Belum dicetak');
        Livewire::test(ListShipments::class)->set('activeTab', 'all')->filterTable('courier', 'SiCepat REG')
            ->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a]);
    }

    public function test_the_row_shows_order_status_recipient_parcel_and_courier_blocks(): void
    {
        $parcel = $this->parcel('Gilang Contoh', ['provider_order_no' => 'TRD99', 'price' => 12000]);

        Livewire::test(ListShipments::class)->set('activeTab', 'all')
            ->assertSee('TRD99')->assertSee('COD Rp250.000')->assertSee('Lacak')
            ->assertSee('Gilang Contoh')->assertSee('Jl. Contoh No.')->assertSee('Buka lead')
            ->assertSee('0,9 kg')->assertSee('Ongkir Rp12.000')
            ->assertSee('JNE REG')->assertSee($parcel->awb)->assertSee('Label belum dicetak')
            ->assertTableActionVisible('print', $parcel)->assertTableActionVisible('markPrinted', $parcel);
    }

    public function test_kendala_cards_split_failed_deliveries_by_cs_follow_up_and_attempts(): void
    {
        $events = fn (int $times) => collect(range(1, $times))->flatMap(fn ($i) => [
            ['at' => now()->subHours(10 - $i * 2)->toIso8601String(), 'status' => ShipmentStatus::OUT_FOR_DELIVERY],
            ['at' => now()->subHours(9 - $i * 2)->toIso8601String(), 'status' => ShipmentStatus::DELIVERY_FAILED, 'description' => 'RUMAH KOSONG'],
        ])->all();
        $once = $this->parcel('Sekali', ['status' => ShipmentStatus::DELIVERY_FAILED, 'events' => $events(1)]);
        $twice = $this->parcel('Dua Kali', ['status' => ShipmentStatus::DELIVERY_FAILED, 'events' => $events(2)]);
        $noted = $this->parcel('Dicatat', ['status' => ShipmentStatus::DELIVERY_FAILED, 'events' => $events(1), 'cs_outcome' => 'redeliver']);

        $page = Livewire::test(ListShipments::class)->set('activeTab', 'delivery_failed')
            ->assertSee('Butuh instruksi')->assertSee('Sudah ditindaklanjuti')->assertSee('Min. 2x percobaan antar');
        $this->assertSame([2, 1], [$page->instance()->counts()['kendala.butuh'], $page->instance()->counts()['kendala.selesai']]);

        $page->set('kendala', 'butuh')->assertCanSeeTableRecords([$once, $twice])->assertCanNotSeeTableRecords([$noted]);
        $page->set('kendala', 'selesai')->assertCanSeeTableRecords([$noted])->assertCanNotSeeTableRecords([$once, $twice]);
        $page->set('kendala', null)->set('minTwoAttempts', true)->assertCanSeeTableRecords([$twice])->assertCanNotSeeTableRecords([$once, $noted]);

        // Leaving the tab drops its choices.
        $page->set('activeTab', 'all');
        $this->assertNull($page->get('kendala'));
        $this->assertFalse($page->get('minTwoAttempts'));
        Livewire::test(ListShipments::class)->set('activeTab', 'all')->assertDontSee('Butuh instruksi');
    }

    public function test_perlu_ditindak_lists_waiting_work_hides_zero_rows_and_links_to_filtered_lists(): void
    {
        $this->assertSame([], $this->inShop(fn () => ShippingTasks::rows()));

        $this->parcel('Gagal Jemput', ['status' => ShipmentStatus::PICKUP_FAILED, 'printed_at' => now()]);
        $this->parcel('Gagal Antar', ['status' => ShipmentStatus::DELIVERY_FAILED, 'printed_at' => now()]);
        $this->parcel('Gagal Antar Dicatat', ['status' => ShipmentStatus::DELIVERY_FAILED, 'printed_at' => now(), 'cs_outcome' => 'refused']);
        $this->parcel('Retur', ['status' => ShipmentStatus::RETURNING, 'printed_at' => now()]);
        $this->parcel('Lama Belum Cetak', ['created_at' => now()->subDays(60)]);
        $this->inShop(fn () => Lead::query()->where('name', 'Retur')->update(['payment_proof_at' => now()]));

        $rows = collect($this->inShop(fn () => ShippingTasks::rows()))->keyBy('key');
        $this->assertSame(['pickup_failed' => 1, 'delivery_failed' => 2, 'returning' => 1, 'unprinted' => 1, 'payment_proof' => 1], $rows->map->count->all());
        $this->assertStringContainsString('tab=pickup_failed', $rows['pickup_failed']['url']);
        $this->assertStringContainsString('periode=all', $rows['unprinted']['url'], 'Every date: the old unprinted label is not hidden by the period.');
        $this->assertStringContainsString('kendala=butuh', $rows['delivery_failed']['url']);

        Livewire::test(ListShipments::class)->assertSee('Perlu ditindak')->assertSee('Retur dalam perjalanan ke gudang');
        Livewire::test(ActionList::class)->assertSee('Gagal antar, belum ditindaklanjuti')->assertSee('Bukti transfer menunggu dicek');
        $this->assertContains(ActionList::class, (new Dashboard)->getWidgets());

        $proof = $this->inShop(fn () => Lead::query()->where('name', 'Retur')->first());
        $other = $this->inShop(fn () => Lead::query()->where('name', 'Gagal Jemput')->first());
        Livewire::test(ListLeads::class)->filterTable('bukti')->assertCanSeeTableRecords([$proof])->assertCanNotSeeTableRecords([$other]);

        // The menu number is red for problems nobody handled: the failed pickup, and the failed delivery and the
        // returning parcel (both in the Gagal antar tab) without a CS note.
        $this->assertSame('3', $this->inShop(fn () => ShipmentResource::getNavigationBadge()));
        $this->assertSame('danger', $this->inShop(fn () => ShipmentResource::getNavigationBadgeColor()));
    }

    public function test_an_agent_sees_counts_and_tasks_of_their_own_leads_and_nothing_of_another_agency(): void
    {
        $agent = $this->member($this->shop, Role::Agent);
        $mine = $this->parcel('Punya Agen', ['status' => ShipmentStatus::PICKUP_FAILED], $agent);
        $theirs = $this->parcel('Punya Admin', ['status' => ShipmentStatus::PICKUP_FAILED]);

        $otherAdmin = User::factory()->create();
        $other = app(ProvisionTenant::class)('Toko Lain', 'toko-lain', $otherAdmin, 'retail');
        $this->inShop(fn () => CarrierAccount::query()->create(['provider' => 'everpro', 'sandbox' => true, 'credentials' => ['client_key' => 'k', 'client_secret' => 's'], 'settings' => []]), $other);
        $foreign = $this->parcel('Agensi Lain', ['status' => ShipmentStatus::PICKUP_FAILED], $otherAdmin, $other);

        $this->actingInTenant($agent, $this->shop);
        $page = Livewire::test(ListShipments::class)->set('activeTab', 'pickup_failed');
        $this->assertSame(1, $page->instance()->counts()['pickup_failed']);
        $page->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs, $foreign]);
        $this->assertSame(1, collect(ShippingTasks::rows())->firstWhere('key', 'pickup_failed')['count']);

        $this->actingInTenant($this->admin, $this->shop);
        $page = Livewire::test(ListShipments::class)->set('activeTab', 'pickup_failed');
        $this->assertSame(2, $page->instance()->counts()['pickup_failed']);
        $page->assertCanNotSeeTableRecords([$foreign]);
    }

    public function test_downloads_csv_of_the_table_and_the_courier_handover_sheet(): void
    {
        $today = $this->parcel('Hari Ini', ['printed_at' => now()]);
        $this->parcel('Kemarin', ['created_at' => now()->subDays(2), 'printed_at' => now()->subDays(2)]);
        $this->parcel('Batal', ['state' => Shipment::CANCELLED, 'status' => ShipmentStatus::CANCELLED]);

        Livewire::test(ListShipments::class)->set('activeTab', 'all')->callAction('exportCsv')->assertFileDownloaded();

        $csv = Livewire::test(ListShipments::class)->set('activeTab', 'all')->instance()->downloadCsv();
        ob_start();
        $csv->sendContent();
        $body = ob_get_clean();
        $this->assertStringContainsString('Resi', $body);
        $this->assertStringContainsString($today->awb, $body);

        $day = CarbonImmutable::now('Asia/Jakarta');
        $parcels = $this->inShop(fn () => HandoverSheet::parcels(ShipmentResource::getEloquentQuery(), $day));
        $this->assertSame([$today->id], $parcels->modelKeys(), 'Only parcels made or printed that day, never cancelled ones.');
        $this->assertStringStartsWith('%PDF', HandoverSheet::pdf($parcels, $this->shop, $day));

        Livewire::test(ListShipments::class)->callAction('handover', ['day' => $day->toDateString()])->assertFileDownloaded('tanda-terima-kurir-'.$day->format('Ymd').'.pdf');
    }
}
