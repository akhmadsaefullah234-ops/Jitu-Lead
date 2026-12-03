<?php

namespace Tests\Feature;

use App\Actions\ProvisionTenant;
use App\Ai\BuyerFacts;
use App\Automation\RetailStages;
use App\Enums\Role;
use App\Filament\Pages\BuyerHistoryPage;
use App\Filament\Pages\Inbox;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Support\ShipmentActions;
use App\Models\AuditLog;
use App\Models\BuyerRiskOverride;
use App\Models\CarrierAccount;
use App\Models\Lead;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaConversation;
use App\Shipping\Buyers\BuyerHistory;
use App\Shipping\Buyers\BuyerHistoryExport;
use App\Shipping\Buyers\BuyerRisk;
use App\Shipping\Buyers\RiskAssessment;
use App\Shipping\Buyers\SafeSheet;
use App\Shipping\Carriers\ShipmentStatus;
use App\Shipping\Shipments\AutoShipments;
use App\Support\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * Riwayat Pembeli (Prompt W): buyers grouped by what happened to their parcels, one .xlsx download, and the
 * delivery-risk warning for CS. Data of one agency only; the buyer and the AI never see it.
 */
class BuyerHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $shop;

    private User $admin;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-03 10:00', 'Asia/Jakarta'));
        $this->admin = User::factory()->create();
        $this->shop = app(ProvisionTenant::class)('Quicker Sport', 'quicker-sport', $this->admin, 'retail');
        $this->account($this->shop);
        $this->actingInTenant($this->admin, $this->shop);
    }

    private function account(Tenant $tenant, array $auto = []): CarrierAccount
    {
        return app(CurrentTenant::class)->run($tenant, fn () => CarrierAccount::query()->updateOrCreate(['provider' => 'everpro'], [
            'sandbox' => true, 'credentials' => ['client_key' => 'k', 'client_secret' => 's'], 'settings' => $auto === [] ? [] : ['auto' => $auto],
        ]));
    }

    private function inShop(callable $fn, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->run($tenant ?? $this->shop, $fn);
    }

    private function lead(string $name, string $phone, array $attributes = [], ?Tenant $tenant = null): Lead
    {
        return $this->inShop(fn () => Lead::create($attributes + [
            'name' => $name, 'phone' => $phone, 'stage_id' => (new RetailStages)->stage(RetailStages::SHIPPING)->getKey(), 'payment_type' => 'cod',
            'shipping_address' => 'Jl. Melati No. '.++$this->n, 'shipping_address_parts' => ['street' => 'Jl. Melati No. '.$this->n, 'kecamatan' => 'Klojen', 'kota' => 'Kota Malang'],
        ]), $tenant);
    }

    private function parcel(Lead $lead, string $status, array $attributes = [], ?Tenant $tenant = null): Shipment
    {
        $final = in_array($status, ShipmentStatus::FINAL, true);

        return $this->inShop(fn () => Shipment::query()->create($attributes + [
            'lead_id' => $lead->getKey(), 'provider' => 'everpro', 'client_order_no' => 'JL-T-'.++$this->n, 'state' => Shipment::SHIPPED,
            'awb' => 'JNE'.str_pad((string) $this->n, 6, '0', STR_PAD_LEFT), 'courier' => 'JNE REG', 'status' => $status, 'is_cod' => true, 'cod_amount' => 200000,
            'final_at' => $final ? now() : null,
        ]), $tenant);
    }

    private function risk(Lead $lead): RiskAssessment
    {
        return $this->inShop(function () use ($lead) {
            BuyerRisk::flush();

            return BuyerRisk::forLead($lead->fresh());
        });
    }

    public function test_buyers_are_grouped_by_their_newest_parcel_and_merged_by_phone(): void
    {
        $ok = $this->lead('Sukses', '081200000001');
        $this->parcel($ok, ShipmentStatus::RETURNED, ['return_cause' => Shipment::CAUSE_COURIER, 'created_at' => now()->subDays(20)]);
        // A repeat order on another lead of the same number: one buyer, the newest parcel decides.
        $this->parcel($this->lead('Sukses Lagi', '0812-0000-0001'), ShipmentStatus::DELIVERED);
        // "Selesai" stage with a parcel that came back: grouped as Retur.
        $this->parcel($this->lead('Retur', '081200000002', ['stage_id' => (new RetailStages)->stage(RetailStages::DONE)->getKey()]), ShipmentStatus::RETURNED);
        $this->parcel($this->lead('Gagal', '081200000003'), ShipmentStatus::DELIVERY_FAILED);
        $waiting = $this->lead('Belum', '081200000004');
        $this->parcel($waiting, ShipmentStatus::CANCELLED, ['state' => Shipment::CANCELLED]);

        $rows = $this->inShop(fn () => BuyerHistory::rows())->keyBy('name');

        $this->assertCount(4, $rows);
        $this->assertSame(BuyerHistory::SUCCESS, $rows['Sukses Lagi']->group);
        $this->assertSame([2, 1, 1], [$rows['Sukses Lagi']->parcels, $rows['Sukses Lagi']->delivered, $rows['Sukses Lagi']->returned]);
        $this->assertSame(200000, $rows['Sukses Lagi']->deliveredValue);
        $this->assertSame(BuyerHistory::RETURNED, $rows['Retur']->group);
        $this->assertStringStartsWith('alasan belum dicatat (resi JNE', $rows['Retur']->returnReasons[0]);
        $this->assertSame(BuyerHistory::PROCESS, $rows['Gagal']->group);
        $this->assertSame(1, $rows['Gagal']->failedAttempts);
        $this->assertSame(BuyerHistory::NOT_SENT, $rows['Belum']->group, 'A cancelled parcel does not count.');
    }

    public function test_another_agency_never_sees_or_counts_these_buyers(): void
    {
        $other = app(ProvisionTenant::class)('Toko Lain', 'toko-lain', User::factory()->create(), 'retail');
        $theirs = $this->lead('Pembeli Lain', '081299999999', [], $other);
        $this->parcel($theirs, ShipmentStatus::RETURNED, ['return_cause' => Shipment::CAUSE_BUYER], $other);
        $this->parcel($theirs, ShipmentStatus::RETURNED, [], $other);
        $mine = $this->lead('Pembeli Saya', '081299999999');

        $this->assertNull($this->risk($mine)->level, 'Returns at another agency never count here.');
        $this->assertSame(['Pembeli Saya'], $this->inShop(fn () => BuyerHistory::rows())->pluck('name')->all());
    }

    public function test_risk_levels_with_reasons(): void
    {
        $buyer = $this->lead('Retur Pembeli', '081211110001');
        $this->parcel($buyer, ShipmentStatus::RETURNED, ['return_cause' => Shipment::CAUSE_BUYER, 'awb' => 'JNEBUYER1']);
        $high = $this->risk($this->lead('Order Baru', '081211110001'));
        $this->assertSame(BuyerRisk::HIGH, $high->level);
        $this->assertStringContainsString('Kesalahan pembeli (resi JNEBUYER1, 03 Des 2026)', $high->reasons[0]);

        $two = $this->lead('Dua Retur', '081211110002');
        $this->parcel($two, ShipmentStatus::RETURNED);
        $this->parcel($two, ShipmentStatus::RETURNING, ['return_cause' => Shipment::CAUSE_ADDRESS]);
        $this->assertSame(BuyerRisk::HIGH, $this->risk($two)->level);

        $courier = $this->lead('Salah Kurir', '081211110003');
        $this->parcel($courier, ShipmentStatus::RETURNED, ['return_cause' => Shipment::CAUSE_COURIER]);
        $this->parcel($courier, ShipmentStatus::RETURNED, ['return_cause' => Shipment::CAUSE_COURIER]);
        $this->parcel($courier, ShipmentStatus::DELIVERED);
        $this->assertSame(BuyerRisk::GOOD, $this->risk($courier)->level, 'Courier faults never count against the buyer.');

        $once = $this->lead('Sekali Retur', '081211110004');
        $this->parcel($once, ShipmentStatus::RETURNED);
        $this->assertSame(BuyerRisk::ATTENTION, $this->risk($once)->level);
        $this->assertStringContainsString('alasan belum dicatat', $this->risk($once)->reasons[0]);

        $failed = $this->lead('Gagal Antar', '081211110005');
        $this->parcel($failed, ShipmentStatus::DELIVERED, ['events' => [['at' => '2026-12-01T10:00:00+07:00', 'status' => ShipmentStatus::DELIVERY_FAILED]]]);
        $this->assertSame(BuyerRisk::ATTENTION, $this->risk($failed)->level);

        $good = $this->lead('Lancar', '081211110006');
        $this->parcel($good, ShipmentStatus::DELIVERED);
        $this->assertSame(BuyerRisk::GOOD, $this->risk($good)->level);

        $this->assertNull($this->risk($this->lead('Baru', '081211110007'))->level);
    }

    public function test_a_similar_address_only_gives_attention_and_the_area_line_is_separate(): void
    {
        $old = $this->lead('Lama', '081233330001', ['shipping_address_parts' => ['street' => 'Jalan Mawar Merah No. 12 RT 3', 'kecamatan' => 'Lowokwaru', 'kota' => 'Kota Malang']]);
        $this->parcel($old, ShipmentStatus::RETURNED, ['return_cause' => Shipment::CAUSE_BUYER]);
        $new = $this->lead('Baru', '081233330002', ['shipping_address_parts' => ['street' => 'Jl. Mawar Merah no 12 RT 3', 'kecamatan' => 'Lowokwaru', 'kota' => 'Kota Malang']]);

        $risk = $this->risk($new);
        $this->assertSame(BuyerRisk::ATTENTION, $risk->level, 'Never "Tinggi" for a similar address.');
        $this->assertStringContainsString('Alamat mirip pembeli lain yang pernah retur', $risk->reasons[0]);
        $this->assertNull($risk->area, 'Too few final parcels in the area.');

        // 10 final parcels in Klojen, 2 returned (20%): an area line, no mark on a new buyer there.
        foreach (range(1, 8) as $i) {
            $this->parcel($this->lead('Klojen '.$i, '08124444000'.$i), ShipmentStatus::DELIVERED);
        }
        $this->parcel($this->lead('Klojen R1', '081244449991'), ShipmentStatus::RETURNED, ['return_cause' => Shipment::CAUSE_COURIER]);
        $this->parcel($this->lead('Klojen R2', '081244449992'), ShipmentStatus::RETURNED, ['return_cause' => Shipment::CAUSE_COURIER]);
        $area = $this->risk($this->lead('Klojen Baru', '081244440099', ['shipping_address' => 'Gg. Lain 1', 'shipping_address_parts' => ['street' => 'Gg. Lain 1', 'kecamatan' => 'Klojen', 'kota' => 'Kota Malang']]));
        $this->assertNull($area->level);
        $this->assertSame('Info wilayah: Kecamatan Klojen 2 dari 10 paket retur (20%)', $area->area);
    }

    public function test_an_admin_corrects_or_removes_a_level_logged_and_privacy_delete_removes_it(): void
    {
        $lead = $this->lead('Koreksi', '081255550001');
        $this->parcel($lead, ShipmentStatus::RETURNED, ['return_cause' => Shipment::CAUSE_BUYER]);

        Livewire::test(BuyerHistoryPage::class)->callTableAction('correct', (string) $lead->id, ['level' => 'none', 'note' => 'Sudah dikonfirmasi salah kurir'])
            ->assertNotified('Penilaian disimpan');

        $risk = $this->risk($lead);
        $this->assertNull($risk->level);
        $this->assertSame(BuyerRisk::HIGH, $risk->computed);
        $this->assertStringContainsString('penilaian dihapus · Sudah dikonfirmasi salah kurir', $risk->details());
        $this->assertTrue(AuditLog::query()->where('tenant_id', $this->shop->id)->where('action', 'buyer_risk.correct')->where('user_id', $this->admin->id)->exists());

        $this->inShop(fn () => $lead->forceDelete());
        $this->assertSame(0, $this->inShop(fn () => BuyerRiskOverride::query()->count()), 'Deleting the buyer deletes the correction.');
        $this->assertSame(0, $this->inShop(fn () => Shipment::query()->count()), 'And the parcels the assessment is read from.');
    }

    public function test_the_hold_switch_holds_a_high_risk_cod_until_cs_approves(): void
    {
        $this->parcel($this->lead('Lama', '081266660001'), ShipmentStatus::RETURNED, ['return_cause' => Shipment::CAUSE_BUYER]);
        $lead = $this->lead('Pesan Lagi', '081266660001');
        $problems = fn () => $this->inShop(fn () => app(AutoShipments::class)->problems($lead->fresh()));

        $this->assertNotContains(AutoShipments::RISK_HOLD, $problems(), 'Off by default.');

        $this->account($this->shop, ['enabled' => true, 'risk_hold' => true]);
        $this->assertContains(AutoShipments::RISK_HOLD, $problems());

        $transfer = $this->lead('Transfer', '081266660001', ['payment_type' => 'transfer', 'paid_at' => now()]);
        $this->assertNotContains(AutoShipments::RISK_HOLD, $this->inShop(fn () => app(AutoShipments::class)->problems($transfer)), 'Only COD is held.');

        $this->inShop(fn () => app(AutoShipments::class)->approveRisk($lead->fresh(), $this->admin));
        $this->assertNotContains(AutoShipments::RISK_HOLD, $problems());
        $this->assertNotNull($lead->fresh()->risk_approved_at);
    }

    public function test_the_ai_never_gets_the_assessment(): void
    {
        $this->parcel($this->lead('Lama', '081277770001'), ShipmentStatus::RETURNED, ['return_cause' => Shipment::CAUSE_BUYER]);
        $lead = $this->lead('Baru', '081277770001');

        $text = $this->inShop(fn () => (new BuyerFacts($lead))->instructions());
        foreach (['retur', 'Riwayat kirim', 'Tinggi', 'risiko'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $text);
        }
    }

    public function test_the_excel_file_has_every_sheet_and_is_formula_safe(): void
    {
        $evil = $this->lead('=HYPERLINK("http://x","klik")', '081288880001');
        $this->parcel($evil, ShipmentStatus::DELIVERED);
        $this->parcel($this->lead('Retur', '081288880002', ['ad_title' => 'Iklan A']), ShipmentStatus::RETURNED, ['is_cod' => false]);
        $this->lead('Belum', '081288880003');

        $path = $this->inShop(fn () => app(BuyerHistoryExport::class)->write(BuyerHistory::rows()));
        $sheets = [];
        $reader = new Reader;
        $reader->open($path);
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();
        @unlink($path);

        $this->assertSame(['Semua', 'Sukses', 'Retur', 'Gagal-Proses', 'Belum dikirim', 'Ringkasan'], array_keys($sheets));
        $this->assertSame(BuyerHistoryExport::HEADER, $sheets['Semua'][0]);
        $this->assertCount(4, $sheets['Semua']);
        $this->assertSame('\'=HYPERLINK("http://x","klik")', $sheets['Sukses'][1][0], 'Text, never a formula.');
        $this->assertSame('Retur', $sheets['Retur'][1][0]);
        $this->assertCount(1, $sheets['Gagal-Proses']);
        $this->assertSame('Belum', $sheets['Belum dikirim'][1][0]);
        $this->assertContains(['Cara bayar', 'Transfer', 1, 0, 1, 100], $sheets['Ringkasan']);
        $this->assertContains(['Iklan', 'Iklan A', 1, 0, 1, 100], $sheets['Ringkasan']);
        $this->assertSame("'-1", SafeSheet::safe('-1'));
        $this->assertSame(5, SafeSheet::safe(5));
    }

    public function test_only_an_admin_opens_and_downloads_and_the_download_is_logged(): void
    {
        $this->parcel($this->lead('Pembeli', '081299990001'), ShipmentStatus::DELIVERED);

        Livewire::test(BuyerHistoryPage::class)->assertSee('Pembeli')->assertSee('Sukses diterima')
            ->callAction('download')->assertFileDownloaded();
        $log = AuditLog::query()->where('action', 'buyer_history.export')->sole();
        $this->assertSame([$this->shop->id, $this->admin->id, 1], [$log->tenant_id, $log->user_id, $log->meta['rows']]);

        $this->actingInTenant($this->member($this->shop, Role::Agent), $this->shop);
        $this->assertFalse(BuyerHistoryPage::canAccess());
        $this->get(BuyerHistoryPage::getUrl(tenant: $this->shop))->assertForbidden();
    }

    public function test_the_warning_shows_in_the_lead_list_inbox_and_resi_form(): void
    {
        $this->parcel($this->lead('Lama', '081211112222'), ShipmentStatus::RETURNED, ['return_cause' => Shipment::CAUSE_BUYER, 'awb' => 'JNERETUR01']);
        $lead = $this->lead('Pesan Lagi', '081211112222');
        $this->inShop(fn () => WaConversation::query()->create(['lead_id' => $lead->id, 'phone' => $lead->phone, 'last_message_at' => now()]));

        Livewire::test(ListLeads::class)->assertSee('Riwayat kirim')->assertSee('Tinggi');
        Livewire::test(Inbox::class, ['leadId' => $lead->id])->assertSee('Riwayat kirim: Tinggi')->assertSee('JNERETUR01');
        $this->assertStringContainsString('Riwayat kirim Tinggi', (string) $this->inShop(fn () => ShipmentActions::riskLine($lead)));
    }
}
