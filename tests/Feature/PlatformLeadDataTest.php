<?php

namespace Tests\Feature;

use App\Actions\ProvisionTenant;
use App\Enums\Role;
use App\Filament\Admin\Pages\LeadData;
use App\Filament\Pages\DataPrivacy;
use App\Models\AuditLog;
use App\Models\DataConsent;
use App\Models\Lead;
use App\Models\Shipment;
use App\Models\Stage;
use App\Models\Tenant;
use App\Models\User;
use App\Privacy\PlatformLeadConsent;
use App\Privacy\PlatformLeadExport;
use App\Shipping\Carriers\ShipmentStatus;
use App\Support\CurrentTenant;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * Data Lead of the platform panel (Prompt Z): only agencies whose admin allowed it are downloaded, off by default,
 * revoking applies at once, platform admins only with two-step verification and their password, logged for the
 * platform and for each agency.
 */
class PlatformLeadDataTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Tenant $shop;

    private Tenant $agency;

    private Tenant $digital;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['is_super_admin' => true, 'password' => 'rahasia-123']);
        $this->shop = app(ProvisionTenant::class)('Toko Satu', 'toko-satu', User::factory()->create(), 'retail');
        $this->agency = app(ProvisionTenant::class)('Agensi Dua', 'agensi-dua', User::factory()->create(), 'properti');
        $this->digital = app(ProvisionTenant::class)('Digital Tiga', 'digital-tiga', User::factory()->create(), 'digital');

        $this->lead($this->shop, 'Pembeli Toko', '081200000001', ['shipping_address_parts' => ['kota' => 'Kota Malang', 'kecamatan' => 'Klojen'], 'deal_value' => 250000]);
        $this->lead($this->agency, 'Klien Properti', '081200000002', ['location' => 'Bekasi']);
        $this->lead($this->digital, 'Pembeli Digital', '081200000003');
    }

    private function lead(Tenant $tenant, string $name, string $phone, array $attributes = []): Lead
    {
        return app(CurrentTenant::class)->run($tenant, fn () => Lead::create($attributes + ['name' => $name, 'phone' => $phone, 'stage_id' => Stage::query()->orderBy('position')->value('id')]));
    }

    private function allow(Tenant $tenant, bool $granted = true): void
    {
        PlatformLeadConsent::set($tenant, $granted, $this->adminOf($tenant));
    }

    /** @return array<string, list<array>> sheet name => rows */
    private function read(string $path): array
    {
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

        return $sheets;
    }

    private function asOwner(): void
    {
        $this->owner->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_nothing_is_downloadable_by_default(): void
    {
        $this->assertFalse(PlatformLeadConsent::granted($this->shop));
        $this->assertSame([], PlatformLeadConsent::grantedTenantIds()->all());

        $result = app(PlatformLeadExport::class)->write([]);
        $sheets = $this->read($result['path']);
        $this->assertSame(0, $result['rows']);
        $this->assertSame([['Kategori', 'Agensi', 'Jumlah lead']], $sheets['Ringkasan']);
    }

    public function test_only_consenting_agencies_are_downloaded_one_sheet_per_category(): void
    {
        $this->allow($this->shop);
        $this->allow($this->agency);
        $parcelLead = Lead::query()->withoutGlobalScopes()->where('name', 'Pembeli Toko')->first();
        app(CurrentTenant::class)->run($this->shop, fn () => Shipment::query()->create(['lead_id' => $parcelLead->id, 'provider' => 'everpro', 'client_order_no' => 'X-1',
            'state' => Shipment::SHIPPED, 'awb' => 'JNE1', 'status' => ShipmentStatus::RETURNED, 'final_at' => now()]));
        $deleted = $this->lead($this->shop, 'Sudah Dihapus', '081200000009');
        app(CurrentTenant::class)->run($this->shop, fn () => $deleted->delete());

        $result = app(PlatformLeadExport::class)->write([]);
        $sheets = $this->read($result['path']);

        $this->assertSame(2, $result['rows']);
        $this->assertEquals([$this->shop->id => 1, $this->agency->id => 1], $result['per_tenant']);
        $this->assertSame([...PlatformLeadExport::HEADER, 'Kelompok kiriman'], $sheets['Retail - toko online'][0]);
        $this->assertSame(['Toko Satu', 'Pembeli Toko', '+6281200000001', 'Kota Malang', 'Klojen'], array_slice($sheets['Retail - toko online'][1], 0, 5));
        $this->assertSame('Retur', end($sheets['Retail - toko online'][1]));
        $this->assertSame('Klien Properti', $sheets['Properti'][1][1]);
        $this->assertCount(1, $sheets['Produk digital'], 'Not consented: header only.');
        $this->assertStringNotContainsString('Sudah Dihapus', json_encode($sheets));

        $only = $this->read(app(PlatformLeadExport::class)->write(['industries' => ['properti']])['path']);
        $this->assertSame(['Properti', 'Ringkasan'], array_keys($only));
    }

    public function test_revoking_applies_at_once(): void
    {
        $this->allow($this->shop);
        $this->assertSame(1, app(PlatformLeadExport::class)->write([])['rows']);

        $this->allow($this->shop, false);
        $this->assertFalse(PlatformLeadConsent::granted($this->shop));
        $this->assertSame(0, app(PlatformLeadExport::class)->write([])['rows']);
        $this->assertSame(2, DataConsent::query()->where('tenant_id', $this->shop->id)->count(), 'Each change is kept with its text version.');
    }

    public function test_only_the_agency_admin_switches_it_in_data_privacy(): void
    {
        $admin = $this->adminOf($this->shop);
        $this->actingInTenant($admin, $this->shop);

        Livewire::test(DataPrivacy::class)->assertSee('Izinkan pengelola platform mengunduh data lead')->assertSee('Tidak diizinkan')
            ->callAction('toggleConsent')->assertNotified('Izin unduh diberikan');
        $consent = PlatformLeadConsent::current($this->shop);
        $this->assertTrue($consent->granted);
        $this->assertSame([$admin->id, PlatformLeadConsent::VERSION], [$consent->user_id, $consent->text_version]);

        $this->actingInTenant($this->member($this->shop, Role::Agent), $this->shop);
        $this->assertFalse(DataPrivacy::canAccess());
    }

    public function test_the_platform_page_needs_a_platform_admin_two_step_and_the_password_and_logs_for_each_agency(): void
    {
        $this->allow($this->shop);

        $this->actingAs($this->adminOf($this->shop));
        $this->get('/admin/data-lead')->assertForbidden();

        $this->actingAs($this->owner);
        $this->get('/admin/profile')->assertOk();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(LeadData::class)->assertSee('Toko Satu')->assertSee('Diizinkan')->assertSee('Belum diizinkan')
            ->assertActionDisabled('download');

        $this->asOwner();
        Livewire::test(LeadData::class)->callAction('download', ['password' => 'salah'])->assertHasActionErrors();
        $this->assertSame(0, AuditLog::query()->count());

        Livewire::test(LeadData::class)->callAction('download', ['password' => 'rahasia-123'])->assertHasNoActionErrors()->assertFileDownloaded();
        $platform = AuditLog::query()->whereNull('tenant_id')->sole();
        $this->assertSame([$this->owner->id, 1], [$platform->user_id, $platform->meta['rows']]);
        $agency = AuditLog::query()->where('tenant_id', $this->shop->id)->sole();
        $this->assertSame('platform_leads.export', $agency->action);

        // The agency sees the download in Data & privasi.
        $this->actingInTenant($this->adminOf($this->shop), $this->shop);
        Livewire::test(DataPrivacy::class)->assertSee('mengunduh 1 lead agensi ini');
    }

    public function test_the_download_is_rate_limited(): void
    {
        $this->allow($this->shop);
        $this->asOwner();

        foreach (range(1, LeadData::PER_HOUR) as $i) {
            Livewire::test(LeadData::class)->callAction('download', ['password' => 'rahasia-123']);
        }

        Livewire::test(LeadData::class)->callAction('download', ['password' => 'rahasia-123'])->assertNotified('Terlalu sering');
        $this->assertSame(LeadData::PER_HOUR, AuditLog::query()->whereNull('tenant_id')->count());
    }
}
