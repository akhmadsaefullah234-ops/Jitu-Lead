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
 * Pengiriman page refresh (Prompt BB, Prompt BC): period picker, status cards (one parcel, one card) and short tabs
 * that filter the table, the keterangan of Gagal antar, Perlu ditindak (Dasbor), downloads and the red menu number. Every count and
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
        $this->assertSame([1, 1, 1, 1, 1, 1], [$counts['unprinted'], $counts['printed'], $counts['pickup_failed'], $counts['out_for_delivery'], $counts['done'], $counts['returning']]);
        $this->assertSame([6, 5, 1], [$counts['all'], $counts['ongoing'], $counts['finished']]);
        $page->assertSee('Perlu resi / gagal buat resi')->assertSee('Diantar ke penerima')->assertSee('Berlangsung');

        $page->set('activeTab', 'pickup_failed')->assertCanSeeTableRecords([$pickup])->assertCanNotSeeTableRecords([$unprinted, $printed, $out]);
        $page->set('activeTab', 'returning')->assertCanSeeTableRecords([$returning])->assertCanNotSeeTableRecords([$delivered]);
        $page->assertDontSee('Total')->assertDontSee('Perlu ditindak');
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
            ->assertSee('Belum dihubungi CS')->assertSee('Sudah dihubungi CS')->assertSee('Min. 2x percobaan antar')
            ->assertDontSee('Butuh instruksi');
        $this->assertSame([2, 1], [$page->instance()->counts()['kendala.butuh'], $page->instance()->counts()['kendala.selesai']]);

        $page->set('kendala', 'butuh')->assertCanSeeTableRecords([$once, $twice])->assertCanNotSeeTableRecords([$noted]);
        $page->set('kendala', 'selesai')->assertCanSeeTableRecords([$noted])->assertCanNotSeeTableRecords([$once, $twice]);
        $page->set('kendala', null)->set('minTwoAttempts', true)->assertCanSeeTableRecords([$twice])->assertCanNotSeeTableRecords([$once, $noted]);

        // Leaving the tab drops its choices.
        $page->set('activeTab', 'all');
        $this->assertNull($page->get('kendala'));
        $this->assertFalse($page->get('minTwoAttempts'));
        Livewire::test(ListShipments::class)->set('activeTab', 'all')->assertDontSee('Belum dihubungi CS');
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
        $this->assertSame(['pickup_failed' => 1, 'delivery_failed' => 1, 'returning' => 1, 'unprinted' => 1, 'payment_proof' => 1], $rows->map->count->all(),
            'Gagal antar holds only the failed delivery without a CS note; the returning parcel has its own card.');
        $this->assertStringContainsString('tab=pickup_failed', $rows['pickup_failed']['url']);
        $this->assertStringContainsString('periode=all', $rows['unprinted']['url'], 'Every date: the old unprinted label is not hidden by the period.');
        $this->assertStringContainsString('kendala=butuh', $rows['delivery_failed']['url']);

        Livewire::test(ListShipments::class)->assertDontSee('Perlu ditindak');
        Livewire::test(ActionList::class)->assertSee('Perlu ditindak')->assertSee('Gagal antar, belum dihubungi CS')
            ->assertSee('Retur dalam perjalanan')->assertSee('Bukti transfer menunggu dicek');
        $this->assertContains(ActionList::class, (new Dashboard)->getWidgets());

        $proof = $this->inShop(fn () => Lead::query()->where('name', 'Retur')->first());
        $other = $this->inShop(fn () => Lead::query()->where('name', 'Gagal Jemput')->first());
        Livewire::test(ListLeads::class)->filterTable('bukti')->assertCanSeeTableRecords([$proof])->assertCanNotSeeTableRecords([$other]);

        // The menu number is red for problems nobody handled, by the cards' definitions: the failed pickup and the
        // failed delivery not contacted by CS (the returning parcel is in "Retur dalam perjalanan").
        $this->assertSame('2', $this->inShop(fn () => ShipmentResource::getNavigationBadge()));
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

    /** One parcel of every kind the cards know, and a few odd ones, all in the period. @return array<string, Shipment> */
    private function everyKind(): array
    {
        $noAwb = ['awb' => null, 'status' => null, 'label_path' => null];

        return [
            'pending' => $this->parcel('Pending', ['state' => Shipment::PENDING] + $noAwb),
            'ordered_error' => $this->parcel('Ditolak', ['state' => Shipment::ORDERED, 'error' => 'Alamat tidak dikenal'] + $noAwb),
            'failed' => $this->parcel('Gagal Resi', ['state' => Shipment::FAILED, 'error' => 'Gagal'] + $noAwb),
            'failed_balance' => $this->parcel('Gagal Saldo', ['state' => Shipment::FAILED, 'balance_wait_at' => now()] + $noAwb),
            'balance' => $this->parcel('Saldo', ['state' => Shipment::PENDING, 'balance_wait_at' => now(), 'error' => 'Saldo kurang'] + $noAwb),
            'unprinted' => $this->parcel('Belum Cetak'),
            'no_status' => $this->parcel('Tanpa Status', ['status' => null]),
            'label_failed' => $this->parcel('Label Gagal', ['label_path' => null, 'label_failed_at' => now()]),
            'printed' => $this->parcel('Sudah Cetak', ['printed_at' => now()]),
            'manual' => $this->parcel('Manual', ['source' => Shipment::MANUAL, 'label_path' => null]),
            'shipped_no_awb' => $this->parcel('Tanpa Resi', ['awb' => null]),
            'pickup_failed' => $this->parcel('Gagal Jemput', ['status' => ShipmentStatus::PICKUP_FAILED, 'printed_at' => now()]),
            'picked_up' => $this->parcel('Diambil', ['status' => ShipmentStatus::PICKED_UP]),
            'in_transit' => $this->parcel('Jalan', ['status' => ShipmentStatus::IN_TRANSIT]),
            'out' => $this->parcel('Diantar', ['status' => ShipmentStatus::OUT_FOR_DELIVERY]),
            'delivery_failed' => $this->parcel('Gagal Antar', ['status' => ShipmentStatus::DELIVERY_FAILED]),
            'delivery_failed_noted' => $this->parcel('Gagal Antar Dicatat', ['status' => ShipmentStatus::DELIVERY_FAILED, 'cs_outcome' => 'redeliver']),
            'returning' => $this->parcel('Retur Jalan', ['status' => ShipmentStatus::RETURNING]),
            'returned' => $this->parcel('Retur Kembali', ['status' => ShipmentStatus::RETURNED, 'final_at' => now()]),
            'delivered' => $this->parcel('Terkirim', ['status' => ShipmentStatus::DELIVERED, 'final_at' => now()]),
            'cancelled' => $this->parcel('Batal', ['state' => Shipment::CANCELLED, 'status' => null]),
            'courier_cancelled' => $this->parcel('Batal Kurir', ['status' => ShipmentStatus::CANCELLED, 'final_at' => now()]),
            'transit_final' => $this->parcel('Aneh', ['status' => ShipmentStatus::IN_TRANSIT, 'final_at' => now()]),
        ];
    }

    public function test_the_status_cards_add_up_to_semua(): void
    {
        $parcels = $this->everyKind();
        $counts = Livewire::test(ListShipments::class)->set('periode', 'all')->instance()->counts();
        $cards = array_keys(ListShipments::CARDS + ListShipments::EXTRA_CARDS);

        $this->assertSame(count($parcels), $counts['all']);
        $this->assertSame($counts['all'], array_sum(array_map(fn ($key) => $counts[$key], $cards)), 'Every card together = the "Semua" tab.');
        $this->assertEqualsCanonicalizing(array_merge(Shipment::CARD_TABS, ['action']), $cards, 'The cards are exactly the partition.');
        $this->assertArrayNotHasKey('all', ListShipments::CARDS, 'No "Total" card: "Semua" is the tab.');
    }

    public function test_no_parcel_is_in_two_cards(): void
    {
        $parcels = $this->everyKind();
        $cards = array_keys(ListShipments::CARDS + ListShipments::EXTRA_CARDS);
        $cardOf = [];

        foreach ($cards as $key) {
            foreach ($this->inShop(fn () => Shipment::query()->tab($key)->pluck('id')->all()) as $id) {
                $cardOf[$id][] = $key;
            }
        }

        foreach ($parcels as $kind => $parcel) {
            $this->assertCount(1, $cardOf[$parcel->id] ?? [], $kind.' is in '.implode(', ', $cardOf[$parcel->id] ?? ['no card']));
        }

        $expected = [
            'pending' => 'needs_awb', 'ordered_error' => 'needs_awb', 'failed' => 'needs_awb', 'failed_balance' => 'needs_awb', 'balance' => 'balance',
            'unprinted' => 'unprinted', 'no_status' => 'unprinted', 'label_failed' => 'action', 'printed' => 'printed', 'manual' => 'printed',
            'shipped_no_awb' => 'action', 'pickup_failed' => 'pickup_failed', 'picked_up' => 'shipping', 'in_transit' => 'shipping',
            'out' => 'out_for_delivery', 'delivery_failed' => 'delivery_failed', 'delivery_failed_noted' => 'delivery_failed',
            'returning' => 'returning', 'returned' => 'returned', 'delivered' => 'done', 'cancelled' => 'cancelled',
            'courier_cancelled' => 'cancelled', 'transit_final' => 'action',
        ];
        $this->assertSame($expected, array_map(fn (Shipment $p) => $cardOf[$p->id][0], $parcels));
    }

    public function test_extra_cards_show_only_when_filled_and_returns_in_transit_can_be_followed_up(): void
    {
        $returning = $this->parcel('Retur Jalan', ['status' => ShipmentStatus::RETURNING]);
        $page = Livewire::test(ListShipments::class);
        $labels = collect($page->instance()->overview()['cards'])->pluck('label');
        $this->assertNotContains('Perlu tindakan', $labels, 'Perlu tindakan is hidden at 0.');
        $this->assertNotContains('Dibatalkan', $labels);
        $this->assertNotContains('Menunggu saldo', $labels);
        $this->assertContains('Retur sudah kembali', $labels);

        $this->parcel('Label Gagal', ['label_path' => null, 'label_failed_at' => now()]);
        $this->assertContains('Perlu tindakan', collect(Livewire::test(ListShipments::class)->instance()->overview()['cards'])->pluck('label'));

        Livewire::test(ListShipments::class)->set('activeTab', 'returning')
            ->assertCanSeeTableRecords([$returning])->assertTableActionVisible('recordFollowUp', $returning)
            ->assertSee('Catatan CS terakhir');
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
