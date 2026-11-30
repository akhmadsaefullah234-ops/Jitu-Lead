<?php

namespace Tests\Feature;

use App\Actions\HandleInboundWhatsApp;
use App\Actions\ProvisionTenant;
use App\Enums\Role;
use App\Enums\WaChannelStatus;
use App\Enums\WaChannelType;
use App\Filament\Admin\Resources\Tenants\Pages\ListTenants;
use App\Filament\Pages\StoreSettingsPage;
use App\Filament\Resources\Properties\Pages\EditProperty;
use App\Filament\Resources\Properties\PropertyResource;
use App\Filament\Resources\StoreOrders\Pages\ListStoreOrders;
use App\Filament\Resources\StoreOrders\StoreOrderResource;
use App\Filament\Support\SettingsCatalog;
use App\Models\Lead;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\StoreOrder;
use App\Models\User;
use App\Models\WaChannel;
use App\Support\PhoneNumber;
use App\WhatsApp\GatewayUrlGuard;
use App\WhatsApp\InboundMessage;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\StoreTestHelpers;
use Tests\TestCase;

/** Toko online (Prompt AA): the platform owner's switch, the agency's store settings, products, store orders and the WhatsApp OK. */
class StoreAdminTest extends TestCase
{
    use RefreshDatabase, StoreTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStore();
        GatewayUrlGuard::resolveUsing(fn (string $host) => ['93.184.216.34']);
        Http::fake(['*' => Http::response(['id' => 'm1', 'events_received' => 1])]);
    }

    protected function tearDown(): void
    {
        GatewayUrlGuard::resolveUsing(null);
        parent::tearDown();
    }

    private function asAdmin(): void
    {
        $this->actingInTenant($this->adminOf($this->shop), $this->shop);
    }

    public function test_the_store_settings_and_orders_open_only_for_an_admin_of_an_agency_whose_store_is_on(): void
    {
        $this->asAdmin();
        $this->get(StoreSettingsPage::getUrl())->assertOk()->assertSee('Toko online')->assertSee('https://quicker.id', false);
        $this->get(StoreOrderResource::getUrl('index'))->assertOk();
        $this->assertContains(StoreSettingsPage::class, array_column(SettingsCatalog::cards(), 'class'));

        $agent = $this->member($this->shop, Role::Agent);
        $this->actingInTenant($agent, $this->shop);
        $this->assertContains($this->get(StoreSettingsPage::getUrl())->getStatusCode(), [403, 404]);
        $this->assertContains($this->get(StoreOrderResource::getUrl('index'))->getStatusCode(), [403, 404]);

        $this->store->forceFill(['enabled' => false])->save();
        $this->asAdmin();
        $this->assertContains($this->get(StoreSettingsPage::getUrl())->getStatusCode(), [403, 404]);
        $this->assertNotContains(StoreSettingsPage::class, array_column(SettingsCatalog::cards(), 'class'));
    }

    public function test_the_agency_sets_its_brand_and_pages_and_the_store_shows_them_at_once(): void
    {
        $this->storeGet('/')->assertOk();
        $version = $this->store->fresh()->cache_version;
        $this->asAdmin();

        Livewire::test(StoreSettingsPage::class)
            ->fillForm(['brand' => 'Quicker Sport', 'color_primary' => '#123456', 'announcement' => 'Gratis ongkir Jawa', 'page_tentang_title' => 'Cerita kami', 'page_tentang_html' => '<p>Sejak 2019.</p>'])
            ->call('save')->assertHasNoFormErrors();

        $store = $this->store->fresh();
        $this->assertSame('Quicker Sport', $store->settings['brand']);
        $this->assertGreaterThan($version, $store->cache_version, 'the cached pages are dropped');
        $this->storeGet('/')->assertSee('Quicker Sport')->assertSee('Gratis ongkir Jawa')->assertSee('#123456', false);
        $this->storeGet('/tentang')->assertSee('Cerita kami')->assertSee('Sejak 2019.');
    }

    public function test_the_platform_owner_switches_a_store_on_with_a_valid_subdomain_and_domain(): void
    {
        $owner = User::factory()->create();
        $owner->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $other = app(ProvisionTenant::class)('Larissa', 'larissa', User::factory()->create(), 'retail');

        Livewire::test(ListTenants::class)
            ->callAction(TestAction::make('store')->table($other), ['enabled' => true, 'subdomain' => 'quicker', 'domain' => ''])
            ->assertHasActionErrors(['subdomain']);
        Livewire::test(ListTenants::class)
            ->callAction(TestAction::make('store')->table($other), ['enabled' => true, 'subdomain' => 'admin', 'domain' => ''])
            ->assertHasActionErrors(['subdomain']);
        Livewire::test(ListTenants::class)
            ->callAction(TestAction::make('store')->table($other), ['enabled' => true, 'subdomain' => 'larissa', 'domain' => 'https://www.Quicker.id/'])
            ->assertHasActionErrors(['domain']);
        $this->assertNull(Store::query()->withoutGlobalScopes()->where('tenant_id', $other->id)->first());

        Livewire::test(ListTenants::class)
            ->callAction(TestAction::make('store')->table($other), ['enabled' => true, 'subdomain' => 'larissa', 'domain' => 'https://www.Larissa.co.id/'])
            ->assertHasNoActionErrors();
        $store = Store::query()->withoutGlobalScopes()->where('tenant_id', $other->id)->firstOrFail();
        $this->assertTrue($store->enabled);
        $this->assertSame(['larissa', 'larissa.co.id'], [$store->subdomain, $store->domain]);
    }

    public function test_a_product_gets_variants_photos_and_stock_on_its_page_and_hand_edits_are_kept_in_the_history(): void
    {
        $this->asAdmin();
        $page = Livewire::test(EditProperty::class, ['record' => $this->shirt->getKey()])->assertSee('Toko online');

        $page->fillForm(['stock' => 25, 'store_featured' => true, 'store_description' => 'Kaos lari ringan.'])->call('save')->assertHasNoFormErrors();
        $shirt = $this->shirt->fresh();
        $this->assertSame(25, $shirt->stock);
        $this->assertTrue($shirt->store_featured);
        $this->assertSame('kaos-lari', $shirt->slug);

        $movement = StockMovement::query()->latest('id')->firstOrFail();
        $this->assertSame(['adjust', 15, 25], [$movement->reason, $movement->change, $movement->stock_after]);
        $this->assertSame($this->adminOf($this->shop)->id, $movement->user_id);

        $this->assertSame('∞', PropertyResource::stockLeft($this->bag->fresh()), 'one variant without a count is unlimited');
        $this->inShop(fn () => $this->white->update(['stock' => 0]));
        $this->assertSame('Menipis: 3', PropertyResource::stockLeft($this->bag->fresh()));
        $this->inShop(fn () => $this->black->update(['stock' => 0]));
        $this->assertSame('Habis', PropertyResource::stockLeft($this->bag->fresh()));
    }

    public function test_a_product_page_without_the_store_switch_has_no_store_section(): void
    {
        $this->store->forceFill(['enabled' => false])->save();
        $this->asAdmin();
        Livewire::test(EditProperty::class, ['record' => $this->shirt->getKey()])->assertDontSee('Foto produk')->assertFormFieldHidden('stock');
    }

    public function test_cs_cancels_a_cod_order_that_waits_and_its_stock_comes_back(): void
    {
        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 2]], ['bayar' => 'cod']))->assertOk();
        $this->assertSame(8, $this->shirt->fresh()->stock);
        $order = $this->inShop(fn () => StoreOrder::query()->latest('id')->firstOrFail());
        $this->asAdmin();

        Livewire::test(ListStoreOrders::class)->assertCanSeeTableRecords([$order])
            ->callAction(TestAction::make('cancel')->table($order), ['why' => 'pembeli tidak bisa dihubungi'])->assertHasNoActionErrors();

        $this->assertSame(StoreOrder::CANCELLED, $order->fresh()->status);
        $this->assertSame(10, $this->shirt->fresh()->stock);
    }

    public function test_cs_confirms_a_cod_order_by_hand(): void
    {
        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]], ['bayar' => 'cod']))->assertOk();
        $order = $this->inShop(fn () => StoreOrder::query()->latest('id')->firstOrFail());
        $this->asAdmin();

        Livewire::test(ListStoreOrders::class)->assertSee([$order->number, 'Menunggu OK COD', 'COD', 'Rp'.number_format($order->total, 0, ',', '.')])
            ->callAction(TestAction::make('confirmCod')->table($order))->assertHasNoActionErrors();

        $this->assertSame(StoreOrder::RECORDED, $order->fresh()->status);
        $this->assertSame(9, $this->shirt->fresh()->stock);
    }

    public function test_the_buyers_ok_on_whatsapp_confirms_the_cod_order(): void
    {
        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]], ['bayar' => 'cod']))->assertOk();
        $order = $this->inShop(fn () => StoreOrder::query()->latest('id')->firstOrFail());
        $channel = $this->inShop(fn () => WaChannel::query()->first() ?? WaChannel::create([
            'type' => WaChannelType::Gateway, 'name' => 'GW', 'phone' => '+6281100000002', 'status' => WaChannelStatus::Connected, 'position' => 1,
            'credentials' => ['base_url' => 'https://gw.example.com', 'api_key' => 'k', 'signing_secret' => 's'],
        ]));

        $inbound = fn (string $text, string $id) => $this->inShop(fn () => app(HandleInboundWhatsApp::class)->message($channel, new InboundMessage(
            $id, PhoneNumber::normalize('081234567890'), 'text', $text, null, CarbonImmutable::now(), 'Sari',
        )));

        $inbound('ini alamatnya sudah benar kan kak?', 'in-1');
        $this->assertSame(StoreOrder::COD_CHECK, $order->fresh()->status, 'a question is not an OK');

        $inbound('OK kak', 'in-2');
        $this->assertSame(StoreOrder::RECORDED, $order->fresh()->status);
        $lead = $this->inShop(fn () => Lead::query()->where('phone', '+6281234567890')->firstOrFail());
        $this->assertSame('Dikemas & dikirim', $lead->stage->name);
    }
}
