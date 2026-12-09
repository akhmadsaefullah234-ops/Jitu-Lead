<?php

namespace Tests\Feature;

use App\Actions\HandleInboundWhatsApp;
use App\Actions\ProvisionTenant;
use App\Enums\AiMode;
use App\Enums\Role;
use App\Enums\WaChannelStatus;
use App\Enums\WaChannelType;
use App\Filament\Resources\StoreCustomers\Pages\ListStoreCustomers;
use App\Filament\Resources\StoreCustomers\StoreCustomerResource;
use App\Models\Lead;
use App\Models\Shipment;
use App\Models\StoreCustomer;
use App\Models\StoreCustomerAddress;
use App\Models\StoreCustomerSession;
use App\Models\StoreLoginCode;
use App\Models\StoreOrder;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaChannel;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Shipping\Carriers\ShipmentStatus;
use App\Store\Customers\CustomerLogin;
use App\Store\Customers\CustomerSession;
use App\Store\Customers\ExportCustomersCsv;
use App\WhatsApp\GatewayUrlGuard;
use App\WhatsApp\InboundMessage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\StoreTestHelpers;
use Tests\TestCase;

/**
 * Prompt AX: optional store accounts. Sign up / in with a WhatsApp number and a one-time code, sign out, wrong and
 * expired codes, sending limits, the same answer for every number, the code never in the Inbox, saved addresses that
 * fill the checkout, "Pesanan saya" only for the proven number, deleting the account, guests still buy, and no
 * crossing between numbers or agencies.
 */
class StoreAccountTest extends TestCase
{
    use RefreshDatabase, StoreTestHelpers;

    private const ADDRESS = ['street' => 'Jl. Kenanga No. 7', 'rt_rw' => '001/002', 'kelurahan' => 'Cihapit', 'kecamatan' => 'Bandung Wetan', 'kota' => 'Bandung', 'provinsi' => 'Jawa Barat', 'kode_pos' => '40114'];

    private WaChannel $channel;

    private bool $gatewayFails = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStore();
        GatewayUrlGuard::resolveUsing(fn (string $host) => str_ends_with($host, 'example.com') ? ['93.184.216.34'] : []);
        Http::fake(fn () => $this->gatewayFails ? Http::response(['error' => 'not on whatsapp'], 400) : Http::response(['id' => 'wamid-1', 'events_received' => 1]));
        $this->channel = $this->gateway($this->shop, 'gw.example.com');
    }

    protected function tearDown(): void
    {
        GatewayUrlGuard::resolveUsing(null);
        parent::tearDown();
    }

    private function gateway(Tenant $tenant, string $host): WaChannel
    {
        return $this->inShop(fn () => WaChannel::create([
            'type' => WaChannelType::Gateway, 'name' => 'GW', 'phone' => '+6281100000002', 'status' => WaChannelStatus::Connected, 'position' => 1,
            'ai_mode' => AiMode::Off, 'credentials' => ['base_url' => 'https://'.$host, 'api_key' => 'k', 'signing_secret' => 's'],
        ]), $tenant);
    }

    /** The sign-in form as a browser sends it, with the page time 10 seconds ago. */
    private function askCode(string $phone = '081234567890', string $host = 'quicker.toko.test', string $ip = '10.0.0.1', array $extra = []): TestResponse
    {
        $time = (string) (now()->getTimestamp() - 10);
        $stamp = $time.'.'.substr(hash_hmac('sha256', 'lead-form-stamp:'.$time, (string) config('app.key')), 0, 16);

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('http://'.$host.'/masuk', ['whatsapp' => $phone, 'lf_ts' => $stamp] + $extra);
    }

    /** @return list<array{to: string, text: string}> what went out of the gateway */
    private function sentCodes(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages'))
            ->map(fn ($pair) => ['to' => (string) $pair[0]['to'], 'text' => (string) $pair[0]['text']])->values()->all();
    }

    private function lastCode(): string
    {
        $sent = $this->sentCodes();
        $this->assertNotEmpty($sent, 'a code went out');
        preg_match('/: (\d{6})\b/', end($sent)['text'], $m);

        return $m[1];
    }

    private function tokenOf(TestResponse $response): string
    {
        $response->assertStatus(303);
        $this->assertMatchesRegularExpression('#/masuk/kode/[A-Za-z0-9]{40}#', (string) $response->headers->get('Location'));

        return substr((string) parse_url((string) $response->headers->get('Location'), PHP_URL_PATH), strlen('/masuk/kode/'));
    }

    private function sessionCookie(TestResponse $response): ?Cookie
    {
        return collect($response->headers->getCookies())->first(fn (Cookie $c) => $c->getName() === CustomerSession::name());
    }

    /** Signs a number in on a store host and returns the cookie value. */
    private function signIn(string $phone = '081234567890', string $host = 'quicker.toko.test'): string
    {
        $this->guest();
        $token = $this->tokenOf($this->askCode($phone, $host));
        $response = $this->post('http://'.$host.'/masuk/kode/'.$token, ['kode' => $this->lastCode()]);
        $response->assertStatus(303);
        $this->assertNotNull($cookie = $this->sessionCookie($response));
        $this->travel(61)->seconds();

        return (string) $cookie->getValue();
    }

    private function as(string $cookie): static
    {
        return $this->withUnencryptedCookie(CustomerSession::name(), $cookie);
    }

    /** The next requests without the account cookie (withUnencryptedCookie keeps it for the rest of the test). */
    private function guest(): static
    {
        $this->unencryptedCookies = [];

        return $this;
    }

    public function test_signing_up_sends_a_code_on_whatsapp_and_the_right_code_signs_in_with_a_store_only_cookie(): void
    {
        $this->storeGet('/masuk')->assertOk()->assertSee('Kirim kode lewat WhatsApp')->assertSee('Daftar tidak wajib');
        $token = $this->tokenOf($this->askCode());

        $sent = $this->sentCodes();
        $this->assertCount(1, $sent);
        $this->assertSame('+6281234567890', $sent[0]['to']);
        $this->assertMatchesRegularExpression('/^Kode masuk akun Quicker: \d{6}\n/', $sent[0]['text']);
        $code = $this->lastCode();

        // The code is never kept readable; the number is encrypted on the request.
        $row = $this->inShop(fn () => StoreLoginCode::query()->firstOrFail());
        $raw = (array) DB::table('store_login_codes')->first();
        $this->assertStringNotContainsString($code, implode('|', array_map('strval', $raw)));
        $this->assertStringNotContainsString('81234567890', (string) $raw['phone']);
        $this->assertEqualsWithDelta(5, $row->expires_at->diffInMinutes(now(), true), 0.1);

        // Not a chat: no lead, no conversation, nothing in the Inbox.
        $this->inShop(function () {
            $this->assertSame(0, Lead::query()->count());
            $this->assertSame(0, WaConversation::query()->count());
            $this->assertSame(0, WaMessage::query()->count());
        });

        $page = $this->storeGet('/masuk/kode/'.$token)->assertOk()->assertSee('0812')->assertSee('7890')->assertDontSee('081234567890');
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));

        $response = $this->post('http://quicker.toko.test/masuk/kode/'.$token, ['kode' => $code]);
        $response->assertStatus(303)->assertHeader('Location', 'http://quicker.toko.test/akun?ok=baru');
        $cookie = $this->sessionCookie($response);
        $this->assertNotNull($cookie);
        $this->assertSame('__Host-toko_akun', $cookie->getName());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertNull($cookie->getDomain());
        $this->assertSame('/', $cookie->getPath());

        $customer = $this->inShop(fn () => StoreCustomer::query()->sole());
        $this->assertSame('+6281234567890', $customer->phone);
        $this->assertNotNull($customer->verified_at);
        $this->assertFalse($customer->promo_opt_in);
        $this->assertNull($customer->lead_id);
        // Only a hash of the cookie is kept.
        $this->assertSame(hash('sha256', $cookie->getValue()), $this->inShop(fn () => StoreCustomerSession::query()->sole()->token_hash));

        $account = $this->as($cookie->getValue())->get('http://quicker.toko.test/akun?ok=baru')->assertOk()->assertSee('Akun saya')->assertSee('081234567890')->assertSee('Akun Anda sudah dibuat', false);
        $this->assertStringContainsString('no-store', (string) $account->headers->get('Cache-Control'));

        // The code works once.
        $this->post('http://quicker.toko.test/masuk/kode/'.$token, ['kode' => $code])->assertStatus(422)->assertSee('tidak berlaku');
    }

    public function test_a_buyer_who_is_already_a_lead_gets_linked_and_no_second_lead(): void
    {
        $lead = $this->inShop(fn () => Lead::create(['name' => 'Sari Dewi', 'phone' => '+6281234567890', 'stage_id' => $this->stage($this->shop, 'Tanya produk')->id, 'owner_id' => $this->adminOf($this->shop)->id]));
        $this->signIn();

        $customer = $this->inShop(fn () => StoreCustomer::query()->sole());
        $this->assertSame($lead->id, $customer->lead_id);
        $this->assertSame('Sari Dewi', $customer->name);
        $this->assertSame(1, $this->inShop(fn () => Lead::query()->count()));
    }

    public function test_the_answer_is_the_same_for_a_number_with_an_account_and_one_without(): void
    {
        $this->signIn('081234567890');

        $known = $this->askCode('081234567890', ip: '10.0.0.7');
        $unknown = $this->askCode('081299998888', ip: '10.0.0.8');

        $this->assertSame($known->getStatusCode(), $unknown->getStatusCode());
        $this->tokenOf($known);
        $this->tokenOf($unknown);
        $this->assertSame($this->storeGet((string) parse_url($known->headers->get('Location'), PHP_URL_PATH))->assertOk()->getStatusCode(),
            $this->storeGet((string) parse_url($unknown->headers->get('Location'), PHP_URL_PATH))->assertOk()->getStatusCode());
    }

    public function test_a_wrong_code_counts_and_five_wrong_codes_end_the_request(): void
    {
        $token = $this->tokenOf($this->askCode());
        $code = $this->lastCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        $this->post('http://quicker.toko.test/masuk/kode/'.$token, ['kode' => $wrong])->assertStatus(422)->assertSee('Sisa 4 percobaan');

        foreach (range(1, 3) as $i) {
            $this->post('http://quicker.toko.test/masuk/kode/'.$token, ['kode' => $wrong])->assertStatus(422);
        }

        $this->post('http://quicker.toko.test/masuk/kode/'.$token, ['kode' => $wrong])->assertStatus(422)->assertSee('Minta kode baru');
        // After five wrong tries even the right code does nothing.
        $response = $this->post('http://quicker.toko.test/masuk/kode/'.$token, ['kode' => $code])->assertStatus(422);
        $this->assertNull($this->sessionCookie($response));
        $this->assertSame(0, $this->inShop(fn () => StoreCustomer::query()->count()));
    }

    public function test_an_expired_code_does_not_sign_in_and_a_new_code_ends_the_old_one(): void
    {
        $token = $this->tokenOf($this->askCode());
        $code = $this->lastCode();
        $this->travel(6)->minutes();

        $this->post('http://quicker.toko.test/masuk/kode/'.$token, ['kode' => $code])->assertStatus(422)->assertSee('tidak berlaku');
        $this->assertSame(0, $this->inShop(fn () => StoreCustomer::query()->count()));

        $first = $this->tokenOf($this->askCode());
        $firstCode = $this->lastCode();
        $this->travel(61)->seconds();
        $this->tokenOf($this->askCode());
        $this->post('http://quicker.toko.test/masuk/kode/'.$first, ['kode' => $firstCode])->assertStatus(422);
    }

    public function test_codes_are_limited_per_number_per_visitor_and_per_store(): void
    {
        config(['store.customers.codes_per_phone_per_day' => 2, 'store.customers.codes_per_ip_per_day' => 3, 'store.customers.codes_per_store_per_day' => 4]);

        $this->tokenOf($this->askCode('081200000001', ip: '10.0.0.1'));
        // A second code to the same number right away waits.
        $this->askCode('081200000001', ip: '10.0.0.1')->assertStatus(429)->assertSee('Tunggu sebentar');
        $this->travel(61)->seconds();
        $this->tokenOf($this->askCode('081200000001', ip: '10.0.0.1'));
        $this->travel(61)->seconds();
        $this->askCode('081200000001', ip: '10.0.0.2')->assertStatus(429)->assertSee('nomor ini sudah diminta beberapa kali');

        $this->tokenOf($this->askCode('081200000002', ip: '10.0.0.1'));
        $this->askCode('081200000003', ip: '10.0.0.1')->assertStatus(429)->assertSee('perangkat ini');

        $this->tokenOf($this->askCode('081200000004', ip: '10.0.0.9'));
        $this->askCode('081200000005', ip: '10.0.0.10')->assertStatus(429)->assertSee('sedang ramai');

        $this->assertCount(4, $this->sentCodes());
        $this->travel(1)->days();
        $this->tokenOf($this->askCode('081200000001', ip: '10.0.0.1'));
    }

    public function test_the_robot_trap_and_a_bad_number_send_nothing(): void
    {
        $this->askCode('081234567890', extra: ['lf_hp_abcdefgh' => 'bot'])->assertStatus(422)->assertSee('Muat ulang');
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->post('http://quicker.toko.test/masuk', ['whatsapp' => '081234567890'])->assertStatus(422);
        $this->askCode('12345')->assertStatus(422)->assertSee('Nomor WhatsApp tidak valid');
        $this->assertSame([], $this->sentCodes());
    }

    public function test_without_a_connected_whatsapp_number_signing_in_says_so_and_guests_still_buy(): void
    {
        $this->inShop(fn () => $this->channel->update(['status' => WaChannelStatus::Disconnected]));

        $this->storeGet('/masuk')->assertOk()->assertSee(CustomerLogin::UNAVAILABLE)->assertDontSee('Kirim kode lewat WhatsApp');
        $this->askCode()->assertStatus(429)->assertSee(CustomerLogin::UNAVAILABLE);
        $this->assertSame([], $this->sentCodes());
        $this->storeGet('/checkout')->assertOk()->assertDontSee('Masuk</a> agar alamat', false);

        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]]))->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(1, $this->inShop(fn () => StoreOrder::query()->count()));
    }

    public function test_a_failed_send_tells_the_buyer_and_leaves_no_code(): void
    {
        $this->gatewayFails = true;

        $this->askCode()->assertStatus(429)->assertSee('Kode belum bisa dikirim');
        $this->assertSame(0, $this->inShop(fn () => StoreLoginCode::query()->count()));
    }

    public function test_the_code_echoed_back_by_the_gateway_never_reaches_the_inbox(): void
    {
        $this->tokenOf($this->askCode());
        $text = $this->sentCodes()[0]['text'];
        config(['whatsapp.phone_messages_create_leads' => true]);

        $stored = $this->inShop(fn () => app(HandleInboundWhatsApp::class)->message($this->channel, new InboundMessage(
            'echo-1', '+6281234567890', 'text', $text, null, CarbonImmutable::now(), null, fromMe: true,
        )));

        $this->assertNull($stored);
        $this->inShop(function () {
            $this->assertSame(0, WaMessage::query()->count());
            $this->assertSame(0, Lead::query()->count());
        });
    }

    public function test_signing_out_ends_the_session(): void
    {
        $cookie = $this->signIn();

        $response = $this->as($cookie)->post('http://quicker.toko.test/keluar');
        $response->assertStatus(303)->assertHeader('Location', 'http://quicker.toko.test/masuk?dari=keluar');
        $this->assertTrue($this->sessionCookie($response)->isCleared());
        $this->assertSame(0, $this->inShop(fn () => StoreCustomerSession::query()->count()));

        $this->as($cookie)->get('http://quicker.toko.test/akun')->assertStatus(303)->assertHeader('Location', 'http://quicker.toko.test/masuk');
    }

    public function test_the_buyer_keeps_name_email_and_a_separate_promo_consent_with_its_time(): void
    {
        $cookie = $this->signIn();

        $this->as($cookie)->post('http://quicker.toko.test/akun', ['nama' => 'Sari Dewi', 'email' => 'Sari@Example.com'])->assertStatus(303);
        $customer = $this->inShop(fn () => StoreCustomer::query()->sole());
        $this->assertSame(['Sari Dewi', 'sari@example.com', false, null], [$customer->name, $customer->email, $customer->promo_opt_in, $customer->promo_opt_in_at]);

        $this->travelTo(now()->setTime(10, 0));
        $this->as($cookie)->post('http://quicker.toko.test/akun', ['nama' => 'Sari Dewi', 'email' => '', 'promo' => '1'])->assertStatus(303);
        $customer->refresh();
        $this->assertTrue($customer->promo_opt_in);
        $this->assertTrue($customer->promo_opt_in_at->equalTo(now()));

        $this->as($cookie)->post('http://quicker.toko.test/akun', ['nama' => 'Sari Dewi'])->assertStatus(303);
        $this->assertFalse($customer->refresh()->promo_opt_in);
        $this->assertNull($customer->promo_opt_in_at);

        $this->as($cookie)->post('http://quicker.toko.test/akun', ['nama' => '', 'email' => 'bukan-email'])->assertStatus(422)->assertSee('wajib diisi', false);
    }

    public function test_saved_addresses_use_the_checkout_rules_and_one_is_primary(): void
    {
        $cookie = $this->signIn();

        // The checkout's own address rules: without RT/RW a house number or landmark is needed.
        $this->as($cookie)->post('http://quicker.toko.test/akun/alamat', ['nama' => 'Sari', 'alamat' => ['street' => 'Jl. Kenanga'] + array_diff_key(self::ADDRESS, ['street' => 1, 'rt_rw' => 1])])
            ->assertStatus(422);
        $this->as($cookie)->post('http://quicker.toko.test/akun/alamat', ['nama' => 'Sari', 'alamat' => ['kota' => 'Bandung']])->assertStatus(422);
        $this->assertSame(0, $this->inShop(fn () => StoreCustomerAddress::query()->count()));

        $this->as($cookie)->post('http://quicker.toko.test/akun/alamat', ['nama' => 'Sari Dewi', 'label' => 'Rumah', 'alamat' => self::ADDRESS])->assertStatus(303)->assertHeader('Location', 'http://quicker.toko.test/akun/alamat?ok=alamat');
        $this->as($cookie)->post('http://quicker.toko.test/akun/alamat', ['nama' => 'Sari (kantor)', 'label' => 'Kantor', 'alamat' => ['street' => 'Jl. Asia Afrika No. 8'] + self::ADDRESS])->assertStatus(303);

        [$home, $office] = $this->inShop(fn () => StoreCustomerAddress::query()->orderBy('id')->get()->all());
        $this->assertTrue($home->is_primary);
        $this->assertFalse($office->is_primary);
        $this->assertSame(self::ADDRESS['street'], $home->parts['street']);
        $this->assertStringContainsString('Bandung', $home->summary);
        $this->assertSame('Sari Dewi', $this->inShop(fn () => StoreCustomer::query()->sole()->name), 'the first recipient names an account without a name');

        $this->as($cookie)->get('http://quicker.toko.test/akun/alamat')->assertOk()->assertSee('Jl. Kenanga No. 7')->assertSee('Jl. Asia Afrika No. 8')->assertSee('Utama');

        $this->as($cookie)->post('http://quicker.toko.test/akun/alamat/'.$office->id.'/utama')->assertStatus(303);
        $this->assertTrue($office->fresh()->is_primary);
        $this->assertFalse($home->fresh()->is_primary);

        $this->as($cookie)->post('http://quicker.toko.test/akun/alamat/'.$office->id.'/hapus')->assertStatus(303);
        $this->assertNull($office->fresh());
        $this->assertTrue($home->fresh()->is_primary, 'the remaining address becomes the primary one');
    }

    public function test_the_checkout_is_filled_from_the_primary_address_and_the_order_links_the_lead(): void
    {
        $cookie = $this->signIn();
        $this->as($cookie)->post('http://quicker.toko.test/akun/alamat', ['nama' => 'Sari Dewi', 'alamat' => self::ADDRESS])->assertStatus(303);

        $page = $this->as($cookie)->get('http://quicker.toko.test/checkout')->assertOk()->assertSee('Alamat tersimpan')->assertSee('Jl. Kenanga No. 7')->assertSee('"whatsapp":"081234567890"', false);
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        // A guest sees the plain checkout with an offer to sign in.
        $this->guest()->storeGet('/checkout')->assertOk()->assertDontSee('Alamat tersimpan')->assertDontSee('Jl. Kenanga No. 7')->assertSee('/masuk?lanjut=checkout', false);

        // What the saved address holds passes the checkout as it is.
        $saved = $this->inShop(fn () => StoreCustomerAddress::query()->sole());
        $this->as($cookie)->withCredentials()->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->postJson('http://quicker.toko.test/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]], ['f' => ['nama' => $saved->recipient, 'alamat' => $saved->parts]]))
            ->assertOk()->assertJson(['ok' => true]);

        $lead = $this->inShop(fn () => Lead::query()->sole());
        $this->assertSame($lead->id, $this->inShop(fn () => StoreCustomer::query()->sole()->lead_id));
    }

    public function test_my_orders_show_only_orders_of_the_proven_number_with_status_and_resi(): void
    {
        // Ordered as a guest, before signing up.
        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]]))->assertOk();
        $this->travel(2)->minutes();
        $this->storePost('/checkout', $this->checkout([['p' => $this->bag->id, 'v' => $this->white->id, 'q' => 1]], ['f' => ['whatsapp' => '081399990000', 'nama' => 'Orang Lain']]), ip: '10.0.0.5')->assertOk();
        [$mine, $theirs] = $this->inShop(fn () => StoreOrder::query()->orderBy('id')->get()->all());

        $this->travel(1)->minutes();
        $this->inShop(fn () => Shipment::create(['lead_id' => $mine->lead_id, 'provider' => 'manual', 'client_order_no' => 'X-1', 'awb' => 'JNE123456', 'courier' => 'JNE REG', 'state' => Shipment::ORDERED, 'status' => ShipmentStatus::IN_TRANSIT]));

        // Nothing shows before the number is proven.
        $this->guest()->storeGet('/akun/pesanan')->assertStatus(303);

        $cookie = $this->signIn('081234567890');
        $this->as($cookie)->get('http://quicker.toko.test/akun/pesanan')->assertOk()
            ->assertSee($mine->number)->assertSee('JNE123456')->assertSee(ShipmentStatus::label(ShipmentStatus::IN_TRANSIT))
            ->assertDontSee($theirs->number);

        $other = $this->signIn('081399990000');
        $this->as($other)->get('http://quicker.toko.test/akun/pesanan')->assertOk()->assertSee($theirs->number)->assertDontSee($mine->number)->assertDontSee('JNE123456');
    }

    public function test_one_number_cannot_touch_another_numbers_addresses(): void
    {
        $a = $this->signIn('081234567890');
        $this->as($a)->post('http://quicker.toko.test/akun/alamat', ['nama' => 'Sari', 'alamat' => self::ADDRESS])->assertStatus(303);
        $address = $this->inShop(fn () => StoreCustomerAddress::query()->sole());

        $b = $this->signIn('081399990000');
        $this->as($b)->get('http://quicker.toko.test/akun/alamat/'.$address->id)->assertNotFound();
        $this->as($b)->post('http://quicker.toko.test/akun/alamat/'.$address->id, ['nama' => 'Maling', 'alamat' => self::ADDRESS])->assertNotFound();
        $this->as($b)->post('http://quicker.toko.test/akun/alamat/'.$address->id.'/hapus')->assertNotFound();
        $this->as($b)->post('http://quicker.toko.test/akun/alamat/'.$address->id.'/utama')->assertNotFound();
        $this->as($b)->get('http://quicker.toko.test/akun/alamat')->assertOk()->assertDontSee('Jl. Kenanga');
        $this->assertSame('Sari', $address->fresh()->recipient);
    }

    public function test_accounts_of_two_agencies_never_cross(): void
    {
        $other = app(ProvisionTenant::class)('Toko Lain', 'toko-lain', User::factory()->create(), 'retail');
        $this->makeStore($other, 'lain');
        $this->gateway($other, 'gw2.example.com');

        $here = $this->signIn('081234567890', 'quicker.toko.test');
        $this->as($here)->post('http://quicker.toko.test/akun/alamat', ['nama' => 'Sari', 'alamat' => self::ADDRESS])->assertStatus(303);

        // The cookie of one store means nothing on another store's host.
        $this->as($here)->get('http://lain.toko.test/akun')->assertStatus(303)->assertHeader('Location', 'http://lain.toko.test/masuk');
        $this->as($here)->get('http://lain.toko.test/checkout')->assertOk()->assertDontSee('Jl. Kenanga');

        // The same number at the other agency is another account, made by its own code.
        $there = $this->signIn('081234567890', 'lain.toko.test');
        $this->as($there)->get('http://lain.toko.test/akun/alamat')->assertOk()->assertDontSee('Jl. Kenanga');
        $address = $this->inShop(fn () => StoreCustomerAddress::query()->sole());
        $this->as($there)->get('http://lain.toko.test/akun/alamat/'.$address->id)->assertNotFound();

        $this->assertSame(1, $this->inShop(fn () => StoreCustomer::query()->count()));
        $this->assertSame(1, $this->inShop(fn () => StoreCustomer::query()->count(), $other));
        $this->assertSame(0, $this->inShop(fn () => StoreCustomerAddress::query()->count(), $other));
        // Each agency's codes went out from its own number.
        $this->assertCount(2, Http::recorded(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://gw2.example.com/') || str_starts_with($r->url(), 'https://gw.example.com/')));
    }

    public function test_forms_from_another_site_or_another_store_are_refused(): void
    {
        $cookie = $this->signIn();

        $this->as($cookie)->withHeader('Origin', 'https://evil.example')->post('http://quicker.toko.test/akun', ['nama' => 'X'])->assertForbidden();
        $this->as($cookie)->withHeader('Sec-Fetch-Site', 'same-site')->post('http://quicker.toko.test/akun/hapus', ['setuju' => '1'])->assertForbidden();
        $this->as($cookie)->withHeader('Origin', 'https://lain.toko.test')->post('http://quicker.toko.test/keluar')->assertForbidden();
        $this->assertSame(1, $this->inShop(fn () => StoreCustomer::query()->count()));

        $this->as($cookie)->withHeader('Origin', 'http://quicker.toko.test')->withHeader('Sec-Fetch-Site', 'same-origin')->post('http://quicker.toko.test/akun', ['nama' => 'Sari'])->assertStatus(303);
    }

    public function test_public_pages_set_no_cookie_and_stay_cacheable_and_the_account_never_reaches_the_crm(): void
    {
        $cookie = $this->signIn();

        foreach (['/', '/produk', '/produk/'.$this->inShop(fn () => $this->shirt->fresh()->slug), '/privasi'] as $path) {
            $page = $this->as($cookie)->get('http://quicker.toko.test'.$path)->assertOk();
            $this->assertSame([], $page->headers->getCookies(), $path);
            $this->assertStringContainsString('public', (string) $page->headers->get('Cache-Control'), $path);
            $page->assertDontSee('081234567890');
        }

        // The store's account pages do not exist on the app host, and the cookie is no CRM login.
        $this->as($cookie)->get('http://localhost/akun')->assertNotFound();
        $this->as($cookie)->get('http://localhost/app')->assertRedirect();
    }

    public function test_deleting_the_account_removes_its_data_and_keeps_the_crm_order(): void
    {
        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 1]]))->assertOk();
        $cookie = $this->signIn();
        $this->as($cookie)->post('http://quicker.toko.test/akun/alamat', ['nama' => 'Sari', 'alamat' => self::ADDRESS])->assertStatus(303);
        $this->as($cookie)->get('http://quicker.toko.test/akun/hapus')->assertOk()->assertSee('Hapus akun saya');

        $this->as($cookie)->post('http://quicker.toko.test/akun/hapus')->assertStatus(422);
        $this->assertSame(1, $this->inShop(fn () => StoreCustomer::query()->count()));

        $response = $this->as($cookie)->post('http://quicker.toko.test/akun/hapus', ['setuju' => '1']);
        $response->assertStatus(303)->assertHeader('Location', 'http://quicker.toko.test/masuk?dari=hapus');
        $this->assertTrue($this->sessionCookie($response)->isCleared());

        $this->inShop(function () {
            $this->assertSame(0, StoreCustomer::query()->count());
            $this->assertSame(0, StoreCustomerAddress::query()->count());
            $this->assertSame(0, StoreCustomerSession::query()->count());
            $this->assertSame(0, StoreLoginCode::query()->count());
            // The order and the lead stay with the seller.
            $this->assertSame(1, StoreOrder::query()->count());
            $this->assertSame(1, Lead::query()->count());
            $this->assertNotNull(Lead::query()->sole()->order_items);
        });
        $this->as($cookie)->get('http://quicker.toko.test/akun')->assertStatus(303);
    }

    public function test_the_privacy_page_says_what_an_account_keeps_and_how_to_delete_it(): void
    {
        $this->storeGet('/privasi')->assertOk()->assertSee('Akun pelanggan (tidak wajib)')->assertSee('Hapus akun', false)->assertSee('persetujuan menerima promo');

        // Under the agency's own text too.
        $this->inShop(fn () => $this->store->forceFill(['pages' => ['privasi' => ['html' => '<p>Teks privasi kami sendiri.</p>']], 'cache_version' => 99])->save());
        $this->storeGet('/privasi')->assertOk()->assertSee('Teks privasi kami sendiri.')->assertSee('Akun pelanggan (tidak wajib)');
    }

    public function test_the_crm_lists_store_customers_with_their_orders_and_only_admins_export(): void
    {
        $this->storePost('/checkout', $this->checkout([['p' => $this->shirt->id, 'q' => 2]]))->assertOk();
        $cookie = $this->signIn('081234567890');
        $this->as($cookie)->post('http://quicker.toko.test/akun', ['nama' => 'Sari Dewi', 'promo' => '1'])->assertStatus(303);
        $this->signIn('081399990000');
        $total = $this->inShop(fn () => StoreOrder::query()->sole()->total);

        $this->actingInTenant($this->adminOf($this->shop), $this->shop);
        $this->get($this->crmUrl())->assertOk()->assertSee('Sari Dewi')->assertSee('+6281399990000');

        $sari = $this->inShop(fn () => StoreCustomer::query()->where('phone', '+6281234567890')->sole());
        $new = $this->inShop(fn () => StoreCustomer::query()->where('phone', '+6281399990000')->sole());
        Livewire::test(ListStoreCustomers::class)
            ->assertCanSeeTableRecords([$sari, $new])
            ->filterTable('bought', true)->assertCanSeeTableRecords([$sari])->assertCanNotSeeTableRecords([$new])
            ->resetTableFilters()
            ->filterTable('promo_opt_in', true)->assertCanSeeTableRecords([$sari])->assertCanNotSeeTableRecords([$new])
            ->resetTableFilters()
            ->searchTable('Sari')->assertCanSeeTableRecords([$sari])->assertCanNotSeeTableRecords([$new]);

        $csv = Livewire::test(ListStoreCustomers::class)->filterTable('bought', true)->call('exportCsv');
        $csv->assertFileDownloaded();
        $content = $this->exportOf($sari);
        $this->assertStringContainsString('Sari Dewi', $content);
        $this->assertStringContainsString(',Ya,', $content);
        $this->assertStringContainsString(',1,'.$total.',', $content);

        // Team leaders see the list without the export; agents see nothing.
        $this->actingInTenant($this->member($this->shop, Role::Manager), $this->shop);
        $this->get($this->crmUrl())->assertOk();
        Livewire::test(ListStoreCustomers::class)->assertActionHidden('export');
        $this->actingInTenant($this->member($this->shop, Role::Agent), $this->shop);
        $this->assertContains($this->get($this->crmUrl())->getStatusCode(), [403, 404]);
    }

    /** The CRM page on the app host (the last store request moved the URL generator's host). */
    private function crmUrl(): string
    {
        return 'http://localhost'.parse_url(StoreCustomerResource::getUrl('index'), PHP_URL_PATH);
    }

    private function exportOf(StoreCustomer $customer): string
    {
        $out = fopen('php://memory', 'w+');
        app(ExportCustomersCsv::class)(StoreCustomerResource::withTotals(StoreCustomer::query())->whereKey($customer->id), $out);
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
