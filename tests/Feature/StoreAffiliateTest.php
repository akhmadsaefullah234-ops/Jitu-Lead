<?php

namespace Tests\Feature;

use App\Actions\ProvisionTenant;
use App\Filament\Pages\AffiliateSettingsPage;
use App\Filament\Resources\AffiliatePayouts\Pages\ReadyPayouts;
use App\Filament\Resources\Affiliates\Pages\ListAffiliates;
use App\Models\Affiliate;
use App\Models\AffiliateClick;
use App\Models\AffiliateCommission;
use App\Models\AffiliateProgram;
use App\Models\Lead;
use App\Models\Shipment;
use App\Models\StoreCustomer;
use App\Models\StoreOrder;
use App\Models\Tenant;
use App\Models\User;
use App\Shipping\Carriers\ShipmentStatus;
use App\Store\Affiliates\AffiliateLinks;
use App\Store\Affiliates\Commissions;
use App\Store\Affiliates\Payouts;
use App\Store\Customers\CustomerSession;
use App\Store\PlaceOrder;
use App\Support\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\StoreTestHelpers;
use Tests\TestCase;

/**
 * Prompt AY: "Quicker Partner", the store's affiliate programme. Last link clicked in 30 days, self-referral refused,
 * commission pending -> approved -> paid, void on cancel / failed delivery / return, tier and bonuses, frozen amounts,
 * tenant isolation, switch off (404, no cookie), public pages still cacheable, the payout account never on the
 * affiliate's dashboard.
 */
class StoreAffiliateTest extends TestCase
{
    use RefreshDatabase, StoreTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStore();
        Http::fake(['*' => Http::response(['events_received' => 1])]);
        $this->inShop(fn () => $this->bag->update(['slug' => 'tas-badminton']));
    }

    /** The owner saved the numbers (bag 25.000, shirt nothing) and switched the programme on. */
    private function program(array $settings = [], bool $enabled = true): AffiliateProgram
    {
        return $this->inShop(function () use ($settings, $enabled) {
            $program = AffiliateProgram::query()->firstOrNew();
            $program->forceFill(['enabled' => $enabled, 'configured_at' => now(), 'settings' => array_replace([
                'commissions' => [['property_id' => $this->bag->id, 'amount' => 25000]],
                'tiers' => [['name' => 'Starter', 'min' => 0, 'extra' => 0], ['name' => 'Silver', 'min' => 10, 'extra' => 3000]],
                'first_sale_bonus' => 20000, 'monthly_bonus_packages' => 50, 'monthly_bonus_amount' => 250000, 'buyer_discount' => 10000,
                'min_payout' => 50000, 'hold_days' => 7, 'sample_after' => 3, 'payout_day' => 'Jumat', 'captions' => 'Beli di sini: {link}',
            ], $settings)])->save();

            return $program;
        });
    }

    private function affiliate(string $phone = '+6281299990000', string $code = 'SARI7KQ', ?Tenant $tenant = null): Affiliate
    {
        return $this->inShop(function () use ($phone, $code) {
            $customer = StoreCustomer::create(['phone' => $phone, 'name' => 'Sari Afiliasi', 'verified_at' => now()]);

            return Affiliate::create([
                'store_customer_id' => $customer->id, 'phone_hash' => $customer->phone_hash, 'code' => $code, 'nickname' => 'Sari Smash',
                'payout_provider' => 'BCA', 'payout_number' => '1234567890', 'payout_holder' => 'Sari Wulandari', 'status' => Affiliate::ACTIVE,
                'terms_accepted_at' => now(), 'approved_at' => now(),
            ]);
        }, $tenant);
    }

    /** A signed-in store customer (Prompt AX session), returned as the cookie value. */
    private function signedIn(StoreCustomer $customer): string
    {
        $token = Str::random(48);
        $this->inShop(fn () => $customer->sessions()->create(['token_hash' => hash('sha256', $token), 'host' => 'quicker.toko.test', 'expires_at' => now()->addDay()]));

        return $token;
    }

    private function refCookie(TestResponse $response): ?Cookie
    {
        return collect($response->headers->getCookies())->first(fn (Cookie $c) => $c->getName() === AffiliateLinks::cookieName());
    }

    /** Opens an affiliate link and returns the attribution cookie value. */
    private function click(string $code = 'SARI7KQ', string $path = '/produk/tas-badminton'): string
    {
        $response = $this->storeGet($path.'?ref='.$code.'&utm_source=ig');
        $response->assertStatus(302);
        $this->assertSame('http://quicker.toko.test'.rtrim($path, '/').'?utm_source=ig', $response->headers->get('Location'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $cookie = $this->refCookie($response);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly() && $cookie->isSecure());

        return (string) $cookie->getValue();
    }

    private function buy(?string $cookie, string $phone = '081234567890', int $quantity = 1, array $overrides = []): TestResponse
    {
        if ($cookie !== null) {
            $this->withUnencryptedCookie(AffiliateLinks::cookieName(), $cookie);
        }

        return $this->withCredentials()->storePost('/checkout', $this->checkout([['p' => $this->bag->id, 'v' => $this->white->id, 'q' => $quantity]], array_replace_recursive(['f' => ['whatsapp' => $phone]], $overrides)));
    }

    private function lastOrder(): StoreOrder
    {
        return $this->inShop(fn () => StoreOrder::query()->latest('id')->firstOrFail());
    }

    private function deliver(StoreOrder $order, string $status = ShipmentStatus::DELIVERED, ?\DateTimeInterface $at = null): Shipment
    {
        return $this->inShop(fn () => Shipment::create(['lead_id' => $order->lead_id, 'provider' => 'manual', 'client_order_no' => 'X-'.$order->id.'-'.Str::random(4), 'awb' => 'JNE'.random_int(100000, 999999),
            'courier' => 'JNE REG', 'state' => Shipment::SHIPPED, 'status' => $status, 'final_at' => $at ?? now()]));
    }

    private function settle(): array
    {
        return $this->inShop(fn () => app(Commissions::class)->settle());
    }

    private function lines(?string $type = null)
    {
        return $this->inShop(fn () => AffiliateCommission::query()->when($type, fn ($q) => $q->where('type', $type))->orderBy('id')->get());
    }

    public function test_switch_off_means_404_no_cookie_and_cacheable_public_pages(): void
    {
        $this->affiliate();

        // No programme at all, then one switched on but never saved: nothing answers, no link sets a cookie.
        $this->storeGet('/afiliasi')->assertNotFound();
        $this->storeGet('/afiliasi/dasbor')->assertNotFound();
        $this->inShop(fn () => AffiliateProgram::query()->forceCreate(['enabled' => true, 'settings' => ['buyer_discount' => 10000]]));
        $this->storeGet('/afiliasi')->assertNotFound();

        $page = $this->storeGet('/produk/tas-badminton?ref=SARI7KQ')->assertOk();
        $this->assertNull($this->refCookie($page));
        $this->assertSame([], $page->headers->getCookies());
        $this->storeGet('/a/SARI7KQ')->assertNotFound();
        $this->storeGet('/')->assertDontSee('Program afiliasi');

        // Saved and on: the programme answers, and plain public pages stay cookie-free and public.
        $this->program();
        $this->storeGet('/afiliasi')->assertOk()->assertSee('Gabung gratis')->assertSee('Rp25.000')->assertSee('Silver');
        $home = $this->storeGet('/')->assertOk()->assertSee('Program afiliasi');
        $this->assertSame([], $home->headers->getCookies());
        $this->assertStringContainsString('public', (string) $home->headers->get('Cache-Control'));
        $this->assertSame([], $this->storeGet('/afiliasi')->headers->getCookies());
        $this->storeGet('/privasi')->assertSee('Cookie atribusi')->assertSee('30 hari');
    }

    public function test_the_program_cannot_be_switched_on_before_the_owner_saves_the_numbers(): void
    {
        $this->actingInTenant($this->adminOf($this->shop), $this->shop);

        // The proposal fills the form (bag matched by name), but nothing is saved and the switch is locked.
        $page = Livewire::test(AffiliateSettingsPage::class)->assertFormSet(['buyer_discount' => 10000, 'min_payout' => 50000])
            ->assertFormFieldIsDisabled('enabled');
        $this->assertSame([[$this->bag->id, 25000]], array_map(fn ($r) => [(int) $r['property_id'], (int) $r['amount']], array_values($page->get('data.commissions'))));
        $this->assertNull(AffiliateProgram::query()->first());

        $page->set('data.enabled', true)->call('save')->assertHasNoErrors();
        $program = AffiliateProgram::query()->firstOrFail();
        $this->assertNotNull($program->configured_at);
        $this->assertFalse($program->enabled, 'the first save stores the numbers only');
        $this->assertSame(25000, $program->settings()->commissionFor($this->bag->id));

        Livewire::test(AffiliateSettingsPage::class)->assertFormFieldIsEnabled('enabled')->set('data.enabled', true)->call('save');
        $this->assertTrue(AffiliateProgram::query()->firstOrFail()->enabled);

        // Commission + top tier extra above the ad cost of one closing is refused.
        Livewire::test(AffiliateSettingsPage::class)->set('data.tiers', [['name' => 'Starter', 'min' => 0, 'extra' => 0], ['name' => 'Top', 'min' => 5, 'extra' => 60000]])
            ->call('save')->assertHasErrors(['data.commissions']);
    }

    public function test_joining_with_a_store_account_encrypts_the_payout_account_and_the_dashboard_never_shows_it(): void
    {
        $this->program();
        $customer = $this->inShop(fn () => StoreCustomer::create(['phone' => '+6281288887777', 'name' => 'Budi', 'verified_at' => now()]));
        $this->storeGet('/afiliasi/gabung')->assertOk()->assertSee('Masuk dengan WhatsApp');
        $this->withUnencryptedCookie(CustomerSession::name(), $this->signedIn($customer));

        $this->post('http://quicker.toko.test/afiliasi/gabung', ['nickname' => 'Budi Smash', 'channel' => 'instagram', 'provider' => 'BCA', 'number' => '9876543210', 'holder' => 'Budi Santoso'])
            ->assertStatus(422)->assertSee('Centang persetujuan');
        $this->post('http://quicker.toko.test/afiliasi/gabung', ['nickname' => 'Budi Smash', 'channel' => 'instagram', 'provider' => 'BCA', 'number' => '9876543210', 'holder' => 'Budi Santoso', 'terms' => '1'])
            ->assertStatus(303)->assertHeader('Location', 'http://quicker.toko.test/afiliasi/dasbor?ok=gabung');

        $affiliate = $this->inShop(fn () => Affiliate::query()->firstOrFail());
        $this->assertSame(Affiliate::ACTIVE, $affiliate->status, 'verified number, nothing suspicious, manual approval off');
        $raw = implode('|', array_map('strval', (array) DB::table('affiliates')->first()));
        $this->assertStringNotContainsString('9876543210', $raw);
        $this->assertStringNotContainsString('Budi Santoso', $raw);
        $this->assertSame('9876543210', $affiliate->payout_number);

        $dash = $this->storeGet('/afiliasi/dasbor')->assertOk()->assertSee($affiliate->code)->assertSee('BCA ••••3210')
            ->assertDontSee('9876543210')->assertDontSee('Budi Santoso')->assertSee('/a/'.$affiliate->code, false);
        $this->assertStringContainsString('no-store', (string) $dash->headers->get('Cache-Control'));

        // One account per number: a second sign-up goes to the dashboard.
        $this->post('http://quicker.toko.test/afiliasi/gabung', ['nickname' => 'Budi Dua', 'provider' => 'BCA', 'number' => '1111111111', 'holder' => 'Budi', 'terms' => '1'])->assertStatus(303)
            ->assertHeader('Location', 'http://quicker.toko.test/afiliasi/dasbor');
        $this->assertSame(1, $this->inShop(fn () => Affiliate::query()->count()));

        // "Setujui manual": the next sign-up waits.
        $this->inShop(fn () => AffiliateProgram::query()->update(['manual_approval' => true]));
        $other = $this->inShop(fn () => StoreCustomer::create(['phone' => '+6281277776666', 'verified_at' => now()]));
        $this->withUnencryptedCookie(CustomerSession::name(), $this->signedIn($other));
        $this->post('http://quicker.toko.test/afiliasi/gabung', ['nickname' => 'Rina', 'provider' => 'DANA', 'number' => '081277776666', 'holder' => 'Rina', 'terms' => '1'])->assertStatus(303);
        $this->assertSame(Affiliate::PENDING, $this->inShop(fn () => Affiliate::query()->where('nickname', 'Rina')->value('status')));
    }

    public function test_an_order_through_the_link_gets_the_discount_and_a_pending_commission_frozen_at_order_time(): void
    {
        $this->program();
        $affiliate = $this->affiliate();
        $cookie = $this->click();
        $this->assertSame(1, $this->inShop(fn () => $affiliate->clicks()->count()));

        $preview = $this->withUnencryptedCookie(AffiliateLinks::cookieName(), $cookie)->withCredentials()
            ->storePost('/checkout/ongkir', ['cart' => [['p' => $this->bag->id, 'v' => $this->white->id, 'q' => 2]], 'alamat' => ['kota' => 'Bandung', 'provinsi' => 'Jawa Barat', 'kecamatan' => 'Bandung Wetan']]);
        $this->assertSame(10000, $preview->json('potongan'));

        $this->buy($cookie, quantity: 2)->assertOk()->assertJson(['ok' => true]);
        $order = $this->lastOrder();
        $this->assertSame($affiliate->id, $order->affiliate_id);
        $this->assertSame(10000, $order->affiliate_discount);
        $this->assertSame(418000 + $order->shipping_cost - 10000, $order->total);
        $lead = $this->inShop(fn () => Lead::query()->findOrFail($order->lead_id));
        $this->assertSame($order->total, (int) $lead->deal_value, 'the CRM order carries the discount');

        $line = $this->lines()->sole();
        $this->assertSame([AffiliateCommission::PENDING, 50000, 2], [$line->status, $line->amount, $line->packages]);

        // A later change of the settings never changes the commission of this order.
        $this->program(['commissions' => [['property_id' => $this->bag->id, 'amount' => 5000]]]);
        $this->assertSame(50000, $line->fresh()->amount);

        // The order page shows the discount; the store order list shows the affiliate.
        $this->storeGet('/pesanan/'.$order->token)->assertSee('Potongan afiliasi');
    }

    public function test_the_last_link_clicked_in_30_days_wins(): void
    {
        $this->program();
        $sari = $this->affiliate();
        $budi = $this->affiliate('+6281211112222', 'BUDI9XY');

        $this->click('SARI7KQ');
        $last = $this->click('BUDI9XY', '/');
        $this->buy($last)->assertOk();
        $this->assertSame($budi->id, $this->lastOrder()->affiliate_id);

        // After 30 days the link no longer counts: no affiliate, no discount.
        $this->travel(31)->days();
        $this->buy($last, '081233334444')->assertOk();
        $this->assertNull($this->lastOrder()->affiliate_id);
        $this->assertSame(0, $this->lastOrder()->affiliate_discount);
        $this->assertSame(1, $this->lines()->count());

        // A suspended affiliate's link sets nothing.
        $this->inShop(fn () => $sari->update(['status' => Affiliate::SUSPENDED]));
        $this->assertNull($this->refCookie($this->storeGet('/?ref=SARI7KQ')->assertOk()));
    }

    public function test_self_referral_by_number_address_or_device_is_refused(): void
    {
        $this->program();
        $affiliate = $this->affiliate('+6281234567890');

        // Same number as the affiliate.
        $this->buy($this->click())->assertOk();
        $order = $this->lastOrder();
        $this->assertNull($order->affiliate_id);
        $this->assertSame(0, $order->affiliate_discount);
        $this->assertSame($order->subtotal + $order->shipping_cost, $order->total);
        $line = $this->lines()->sole();
        $this->assertSame([AffiliateCommission::VOID, 'Rujuk diri sendiri: nomor sama'], [$line->status, $line->void_reason]);

        // Same device the affiliate opened the dashboard with.
        $this->inShop(fn () => $affiliate->update(['device_hashes' => [AffiliateLinks::device(request()->duplicate(server: ['REMOTE_ADDR' => '10.0.0.9', 'HTTP_USER_AGENT' => 'Symfony']))]]));
        $cookie = $this->click();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9']);
        $this->withUnencryptedCookie(AffiliateLinks::cookieName(), $cookie)->withCredentials()
            ->postJson('http://quicker.toko.test/checkout', $this->checkout([['p' => $this->bag->id, 'v' => $this->white->id, 'q' => 1]], ['f' => ['whatsapp' => '081255556666']]))->assertOk();
        $this->assertSame('Rujuk diri sendiri: perangkat sama', $this->lines()->last()->void_reason);

        // Same street and city as an address saved in the affiliate's account.
        $this->inShop(fn () => $affiliate->customer->addresses()->create(['recipient' => 'Sari', 'parts' => ['street' => 'Jl. Melati No. 9', 'kota' => 'Bandung'], 'summary' => 'Jl. Melati No. 9']));
        $this->buy($this->click(), '081277778888', overrides: ['f' => ['alamat' => ['street' => 'jl melati no 9']]])->assertOk();
        $this->assertSame('Rujuk diri sendiri: alamat sama', $this->lines()->last()->void_reason);
    }

    public function test_commission_goes_pending_approved_paid_with_the_first_sale_bonus(): void
    {
        $this->program();
        $affiliate = $this->affiliate();
        $this->buy($this->click(), quantity: 2)->assertOk();
        $order = $this->lastOrder();

        // Not delivered yet: still pending.
        $this->settle();
        $this->assertSame(AffiliateCommission::PENDING, $this->lines()->sole()->status);

        // Delivered: the month counts, but the holding days for returns are not over.
        $this->deliver($order);
        $this->settle();
        $line = $this->lines()->sole();
        $this->assertSame(AffiliateCommission::PENDING, $line->status);
        $this->assertNotNull($line->delivered_at);
        $this->assertSame(Commissions::month(), $line->month);

        $this->travel(8)->days();
        $this->settle();
        $this->assertSame(AffiliateCommission::APPROVED, $this->lines(AffiliateCommission::ORDER)->sole()->status);
        $bonus = $this->lines(AffiliateCommission::FIRST_SALE)->sole();
        $this->assertSame([AffiliateCommission::APPROVED, 20000], [$bonus->status, $bonus->amount]);
        $this->settle();
        $this->assertCount(1, $this->lines(AffiliateCommission::FIRST_SALE), 'the first-sale bonus is paid once');

        // 70.000 approved >= 50.000: on the payout list, with the full account there only.
        $this->actingInTenant($this->adminOf($this->shop), $this->shop);
        Livewire::test(ReadyPayouts::class)->assertCanSeeTableRecords([$affiliate])->assertSee('BCA 1234567890 a.n. Sari Wulandari')->assertSee('Rp70.000')
            ->callTableAction('paid', $affiliate, ['paid_on' => now()->toDateString(), 'note' => 'TRX-1'])->assertHasNoTableActionErrors();
        $this->assertSame([AffiliateCommission::PAID], $this->lines()->pluck('status')->unique()->values()->all());
        $this->assertSame(70000, (int) $this->inShop(fn () => $affiliate->payouts()->sole()->amount));
        Livewire::test(ReadyPayouts::class)->assertCanNotSeeTableRecords([$affiliate]);
        Livewire::test(ListAffiliates::class)->assertCanSeeTableRecords([$affiliate])->assertDontSee('1234567890');
    }

    public function test_under_the_minimum_the_amount_waits_for_a_later_week(): void
    {
        $this->program(['first_sale_bonus' => 0]);
        $affiliate = $this->affiliate();
        $this->buy($this->click())->assertOk();
        $this->deliver($this->lastOrder(), at: now()->subDays(8));
        $this->settle();

        $this->assertSame(25000, (int) $this->lines()->where('status', AffiliateCommission::APPROVED)->sum('amount'));
        $this->assertTrue($this->inShop(fn () => Payouts::ready(AffiliateProgram::current()->settings())->isEmpty()));
    }

    public function test_cancelled_failed_delivery_and_returned_orders_void_the_commission(): void
    {
        $this->program();
        $this->affiliate();

        $this->buy($this->click())->assertOk();
        $cancelled = $this->lastOrder();
        $this->inShop(fn () => app(PlaceOrder::class)->undo($cancelled, 'tes'));

        $this->buy($this->click(), '081233330001')->assertOk();
        $this->deliver($this->lastOrder(), ShipmentStatus::DELIVERY_FAILED);

        $this->buy($this->click(), '081233330002')->assertOk();
        $this->deliver($this->lastOrder(), ShipmentStatus::RETURNED);

        $this->settle();
        $this->assertSame(['Pesanan batal', 'Paket gagal antar', 'Retur'], $this->lines()->pluck('void_reason')->all());
        $this->assertSame([AffiliateCommission::VOID], $this->lines()->pluck('status')->unique()->values()->all());
    }

    public function test_tier_extra_applies_to_the_whole_month_and_the_monthly_bonus_once(): void
    {
        $this->program(['tiers' => [['name' => 'Starter', 'min' => 0, 'extra' => 0], ['name' => 'Silver', 'min' => 3, 'extra' => 3000]],
            'monthly_bonus_packages' => 4, 'monthly_bonus_amount' => 250000, 'first_sale_bonus' => 0]);
        $this->affiliate();

        // Two orders (1 + 3 packages) delivered the same month: 4 packages = Silver for all 4, and the monthly bonus.
        $this->buy($this->click())->assertOk();
        $this->deliver($this->lastOrder(), at: now()->subDays(8));
        $this->settle();
        $this->assertCount(0, $this->lines(AffiliateCommission::TIER), 'one package is still Starter');

        $this->buy($this->click(), '081233330003', 3)->assertOk();
        $this->deliver($this->lastOrder(), at: now()->subDays(8));
        $this->settle();
        $this->assertSame(4 * 3000, (int) $this->lines(AffiliateCommission::TIER)->sum('amount'));
        $this->assertSame(250000, $this->lines(AffiliateCommission::MONTHLY)->sole()->amount);

        $this->settle();
        $this->assertSame(4 * 3000, (int) $this->lines(AffiliateCommission::TIER)->sum('amount'), 'never added twice');
        $this->assertCount(1, $this->lines(AffiliateCommission::MONTHLY));

        // The dashboard shows the tier, and the leaderboard only the nickname and the count.
        $this->storeGet('/afiliasi')->assertSee('Sari Smash')->assertDontSee('Sari Afiliasi')->assertDontSee('Rp262.000');
    }

    public function test_another_agencys_affiliate_code_does_not_count_here(): void
    {
        $this->program();
        $other = app(ProvisionTenant::class)('Toko Lain', 'toko-lain', User::factory()->create(), 'retail');
        $this->makeStore($other, 'lain');
        app(CurrentTenant::class)->run($other, fn () => AffiliateProgram::query()->forceCreate(['enabled' => true, 'configured_at' => now(), 'settings' => []]));
        $this->affiliate('+6281200001111', 'LAIN123', $other);

        $response = $this->storeGet('/?ref=LAIN123')->assertOk();
        $this->assertNull($this->refCookie($response));
        $this->storeGet('/a/LAIN123')->assertStatus(303);
        $this->assertSame(0, $this->inShop(fn () => AffiliateClick::query()->count()));
        $this->assertSame(1, app(CurrentTenant::class)->run($other, fn () => Affiliate::query()->count()));
    }

    public function test_the_dashboard_shows_counts_but_never_a_buyer(): void
    {
        $this->program();
        $affiliate = $this->affiliate();
        $this->buy($this->click())->assertOk();

        $this->withUnencryptedCookie(CustomerSession::name(), $this->signedIn($affiliate->customer));
        $this->storeGet('/afiliasi/dasbor')->assertOk()->assertSee('Komisi menunggu')->assertSee('Rp25.000')
            ->assertDontSee('Sari Dewi')->assertDontSee('081234567890')->assertDontSee('Jl. Mawar')->assertDontSee('1234567890');

        // Leaving: links stop counting.
        $this->post('http://quicker.toko.test/afiliasi/berhenti')->assertStatus(303);
        $this->assertSame(Affiliate::STOPPED, $affiliate->fresh()->status);
        $this->assertNull($this->refCookie($this->storeGet('/?ref=SARI7KQ')));
    }
}
