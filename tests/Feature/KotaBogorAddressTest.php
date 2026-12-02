<?php

namespace Tests\Feature;

use App\Actions\GenerateAiReply;
use App\Actions\HandleInboundWhatsApp;
use App\Actions\ProvisionTenant;
use App\Actions\RecordOrder;
use App\Enums\AiMode;
use App\Enums\WaChannelStatus;
use App\Enums\WaChannelType;
use App\Models\CarrierAccount;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Property;
use App\Models\Region;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaChannel;
use App\Models\WaMessage;
use App\Regions\RegionDirectory;
use App\Shipping\EverproShippingRates;
use App\Shipping\Shipments\ProviderLocations;
use App\Shipping\Shipping;
use App\Shipping\ShippingQuote;
use App\Shipping\ShippingSettings;
use App\Support\CurrentTenant;
use App\Support\PhoneNumber;
use App\WhatsApp\GatewayUrlGuard;
use App\WhatsApp\InboundMessage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Prompt AO part 1 (2-12-2026, leads #1283 and #1290; before them #1006, #1023, #1105): Kota Bogor addresses that
 * Everpro cannot place for certain ("perlu dipilih") still get the order details when the buyer's shipping is free
 * (Jawa & Bali), a place is picked when the form's postal code and kecamatan fit exactly one, and a kecamatan that
 * does not belong to the postal code is flagged for CS instead of corrected silently. "Hanya pakai tarif Everpro" on.
 */
class KotaBogorAddressTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $shop;

    private Property $tas;

    /** @var list<array{path: string, body: array}> */
    private array $everproCalls = [];

    /** postal code => Everpro's places for it */
    private array $places = [];

    /** @var list<array> */
    private array $ai = [];

    private int $n = 0;

    private static function place(string $id, string $village, string $district, string $postal, string $city = 'Kota Bogor'): array
    {
        return ['sub_district_id' => $id, 'sub_district_name' => $village, 'district_name' => $district, 'city_name' => $city, 'province_name' => 'Jawa Barat', 'postal_code' => $postal];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = app(ProvisionTenant::class)('Quicker Sport', 'quicker-sport', User::factory()->create(), 'retail');
        // Quicker's promos: free shipping to Java & Bali, Rp30.000 off elsewhere.
        $this->tas = $this->in(fn () => Property::create(['name' => 'Tas Badminton', 'price_from' => 199000, 'weight_grams' => 300, 'shipping_promos' => [
            ['type' => 'free', 'amount' => 0, 'area' => 'java_bali', 'min_quantity' => 1],
            ['type' => 'discount', 'amount' => 30000, 'area' => 'outside_java_bali', 'min_quantity' => 1],
        ]]));

        foreach ([
            ['32', 'Jawa Barat', 1, null, null], ['32.71', 'Kota Bogor', 2, '32', null], ['32.71.05', 'Bogor Barat', 3, '32.71', null],
            ['32.71.05.1010', 'Curug Mekar', 4, '32.71.05', '16113'], ['32.01', 'Kabupaten Bogor', 2, '32', null], ['32.01.38', 'Gunung Sindur', 3, '32.01', null],
            ['32.01.38.2001', 'Pengasinan', 4, '32.01.38', '16340'],
            ['73', 'Sulawesi Selatan', 1, null, null], ['73.71', 'Kota Makassar', 2, '73', null], ['73.71.01', 'Mariso', 3, '73.71', null],
            ['73.71.01.1001', 'Bontorannu', 4, '73.71.01', '90121'],
        ] as [$code, $name, $level, $parent, $postal]) {
            Region::query()->insert(['code' => $code, 'name' => $name, 'level' => $level, 'parent_code' => $parent, 'postal_code' => $postal, 'search' => RegionDirectory::searchKey($name)]);
        }
        RegionDirectory::flush();

        // #1283: Everpro knows no "Curug Mekar" under 16113, only two other places of Bogor Barat.
        $this->places = [
            '16113' => [self::place('SD-CURUG', 'Curug', 'Bogor Barat', '16113'), self::place('SD-MENTENG', 'Menteng', 'Bogor Barat', '16113'), self::place('SD-ST', 'Kebon Pedes', 'Tanah Sareal', '16113')],
            '16116' => [self::place('SD-LOJI', 'Loji', 'Bogor Barat', '16116'), self::place('SD-CILENDEK', 'Cilendek Barat', 'Tanah Sareal', '16116')],
            '16340' => [self::place('SD-PENGASINAN', 'Pengasinan', 'Gunung Sindur', '16340', 'Kab. Bogor'), self::place('SD-GS', 'Gunung Sindur', 'Gunung Sindur', '16340', 'Kab. Bogor')],
            '16999' => [],
            '90121' => [['province_name' => 'Sulawesi Selatan', 'city_name' => 'Kota Makassar'] + self::place('SD-LETTE', 'Lette', 'Mariso', '90121'),
                ['province_name' => 'Sulawesi Selatan', 'city_name' => 'Kota Makassar'] + self::place('SD-PANAMBUNGAN', 'Panambungan', 'Mariso', '90121')],
        ];

        config(['services.anthropic.key' => 'test-key', 'whatsapp.allow_private_gateway_hosts' => false]);
        GatewayUrlGuard::resolveUsing(fn (string $host) => $host === 'gw.example.com' ? ['93.184.216.34'] : []);
        Http::fake([
            'client-api-sandbox.everpro.id/*' => fn (Request $r) => $this->everproAnswer($r),
            'api.anthropic.com/*' => fn () => Http::response(array_shift($this->ai) ?? $this->text('Baik, Kak.')),
            'gw.example.com/*' => fn () => Http::response(['id' => 'g'.++$this->n]),
        ]);

        $this->in(fn () => CarrierAccount::query()->create([
            'provider' => 'everpro', 'sandbox' => true, 'credentials' => ['client_key' => 'ck', 'client_secret' => 'cs'],
            'settings' => ['origin_id' => 'SD-ORIGIN', 'origin_postal' => '17540', 'service' => 'JNE REG', 'shipment_type' => 'PICKUP'],
        ]));
        $this->shop->forceFill(['shipping' => ['provider' => ShippingSettings::EVERPRO, 'everpro_strict' => true] + $this->shop->shipping])->save();
    }

    protected function tearDown(): void
    {
        GatewayUrlGuard::resolveUsing(null);
        parent::tearDown();
    }

    private function in(callable $fn): mixed
    {
        return app(CurrentTenant::class)->run($this->shop, $fn);
    }

    private function text(string $text): array
    {
        return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    private function everproAnswer(Request $r)
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        $this->everproCalls[] = ['path' => $path, 'body' => $r->data()];

        return match ($path) {
            '/auth/v1/token' => Http::response(['data' => ['token' => 'tok', 'expires' => 86400]]),
            '/shipment/v2/rates' => Http::response(['data' => ['regular' => [['logistic_name' => 'JNE', 'logistic_code' => '', 'rate_code' => 'REG23', 'rate_name' => 'Regular',
                'price' => 15000, 'shipment_price_after_discount' => 15000, 'surcharge' => 0, 'min_duration' => 1, 'max_duration' => 2, 'signed_key' => 'sig']]]]),
            '/location/v1/postalcode' => Http::response(['data' => $this->places[$r->data()['postal_code'] ?? ''] ?? []]),
            default => Http::response(['message' => 'not found', 'data' => []], 404),
        };
    }

    private function rates(): array
    {
        return array_values(array_filter($this->everproCalls, fn ($c) => $c['path'] === '/shipment/v2/rates'));
    }

    private function channel(): WaChannel
    {
        return $this->in(fn () => WaChannel::query()->first() ?? WaChannel::create([
            'type' => WaChannelType::Gateway, 'name' => 'GW', 'phone' => '+6281100000002', 'status' => WaChannelStatus::Connected, 'position' => 1,
            'ai_mode' => AiMode::Off, 'credentials' => ['base_url' => 'https://gw.example.com', 'api_key' => 'k', 'signing_secret' => 's'],
        ]));
    }

    private function says(string $text, string $phone = '6289900001283'): WaMessage
    {
        return $this->in(fn () => app(HandleInboundWhatsApp::class)->message($this->channel(), new InboundMessage(
            'in-'.++$this->n, PhoneNumber::normalize($phone), 'text', $text, null, CarbonImmutable::now(), 'Ria',
        )));
    }

    /** A buyer whose address the form filled in; matched to Everpro the way a changed address is. */
    private function buyer(array $parts, string $province = 'Jawa Barat', string $phone = '6289900001283', string $name = 'Ibu Ria', ?array $match = null): Lead
    {
        $this->says('Halo kak', $phone);

        return $this->in(function () use ($parts, $province, $phone, $name, $match) {
            $lead = Lead::query()->where('phone', PhoneNumber::normalize($phone))->firstOrFail();
            $lead->forceFill(['name' => $name, 'property_id' => $this->tas->id, 'quantity' => 1, 'variant' => 'Hitam', 'shipping_province' => $province,
                'shipping_address' => 'Jl. Raya No. 7, RT 003/RW 004', 'shipping_address_parts' => $parts + ['provinsi' => $province]])->save();

            // An Everpro match kept from before (as on the lead in production), else matched now.
            $match !== null
                ? $lead->forceFill($match + ['provider_location_key' => ProviderLocations::key($lead)])->save()
                : app(ProviderLocations::class)->match($lead);
            $this->channel()->forceFill(['ai_mode' => AiMode::Auto])->save();

            return $lead->fresh();
        });
    }

    private function quote(Lead $lead, string $city = 'Kota Bogor', string $province = 'Jawa Barat'): ShippingQuote
    {
        return $this->in(fn () => Shipping::quote($this->shop->fresh(), $city, $province, [['product_id' => $this->tas->id, 'jumlah' => 1]], null, null, null, null, $lead));
    }

    private function sent(): array
    {
        return $this->in(fn () => WaMessage::query()->where('direction', 'out')->orderBy('id')->pluck('body')->all());
    }

    private function handoffs(): array
    {
        return $this->in(fn () => LeadActivity::query()->where('type', 'ai_handoff')->pluck('body')->all());
    }

    public function test_1283_a_kota_bogor_place_everpro_cannot_pick_still_gets_free_shipping_and_the_details(): void
    {
        // As on #1283: Everpro's Bogor Barat places carry other postal codes than the form's 16113, so not even the
        // kecamatan prices it ("perlu dipilih").
        $candidate = fn (string $id, string $village, string $postal) => ['id' => $id, 'subDistrict' => $village, 'district' => 'Bogor Barat', 'city' => 'Kota Bogor', 'province' => 'Jawa Barat', 'postalCode' => $postal];
        $lead = $this->buyer(['kota' => 'Kota Bogor', 'kecamatan' => 'Bogor Barat', 'kelurahan' => 'Curug Mekar', 'kode_pos' => '16113'], match: [
            'provider_location_state' => ProviderLocations::MULTIPLE, 'provider_location_note' => 'kelurahan "Curug Mekar" tidak ditemukan pasti',
            'provider_location_candidates' => [$candidate('SD-SEMPLAK', 'Semplak', '16115'), $candidate('SD-LOJI', 'Loji', '16117')],
        ]);

        // Without the free-shipping promo this is exactly the old "perlu dipilih" answer.
        $this->in(fn () => $this->tas->forceFill(['shipping_promos' => []])->save());
        $this->assertSame(ShippingQuote::UNCLEAR_DESTINATION, $this->quote($lead)->status);
        $this->in(fn () => $this->tas->forceFill(['shipping_promos' => [['type' => 'free', 'amount' => 0, 'area' => 'java_bali', 'min_quantity' => 1]]])->save());

        $quote = $this->quote($lead);
        $this->assertTrue($quote->ok());
        $this->assertSame([0, 'JNE REG', ShippingSettings::EVERPRO, EverproShippingRates::FREE_UNCERTAIN_NOTE], [$quote->options[0]->price, $quote->options[0]->courier, $quote->source, $quote->sourceNote]);
        $this->assertSame(199000, $quote->toArray()['opsi'][0]['total']);
        $this->assertNotNull($quote->toArray()['opsi'][0]['promo_ongkir'] ?? null, 'The AI can say it is free shipping.');
        $this->assertSame([], $this->rates(), 'The buyer\'s price does not wait for Everpro.');

        // The AI sends the details; nothing says the shipping is being checked, nobody is handed the chat.
        $this->ai = [$this->text("Baik kak, rinciannya:\nTas Badminton Hitam x1 Rp199.000\nOngkir JNE REG: gratis (Rp0)\nTotal Rp199.000\nMohon balas OK bila sudah sesuai ya kak 😊")];
        $this->says('Ongkir ke alamat saya berapa kak?');

        $this->assertNotContains(GenerateAiReply::SHIPPING_CHECK_REPLY, $this->sent());
        $this->assertStringContainsString('Total Rp199.000', (string) last($this->sent()));
        $this->assertSame([], $this->handoffs());

        // Recorded with Rp0 shipping; the place is still to be picked before the resi (resi otomatis waits).
        $recorded = $this->in(fn () => app(RecordOrder::class)($lead->fresh(), [
            'items' => [['product_id' => $this->tas->id, 'varian' => 'Hitam', 'jumlah' => 1]], 'kota' => 'Kota Bogor', 'provinsi' => 'Jawa Barat',
            'alamat' => 'Jl. Raya No. 7, RT 003/RW 004, Curug Mekar', 'status' => 'konfirmasi', 'pembayaran' => 'cod', 'nama' => 'Ibu Ria',
        ], $this->shop->users()->first(), 'AI'));
        $this->assertSame('tercatat', $recorded['status']);
        $fresh = $this->in(fn () => $lead->fresh());
        $this->assertSame([0, 199000, ProviderLocations::MULTIPLE], [(int) $fresh->shipping_cost, (int) $fresh->deal_value, $fresh->provider_location_state]);
    }

    public function test_outside_java_without_a_base_price_is_still_handed_over(): void
    {
        // Makassar: a Rp30.000 discount, not free. Everpro's Mariso places have two postal codes: no price to take it off.
        $candidate = fn (string $id, string $village, string $postal) => ['id' => $id, 'subDistrict' => $village, 'district' => 'Mariso', 'city' => 'Kota Makassar', 'province' => 'Sulawesi Selatan', 'postalCode' => $postal];
        $lead = $this->buyer(['kota' => 'Kota Makassar', 'kecamatan' => 'Mariso', 'kelurahan' => 'Bontorannu'], 'Sulawesi Selatan', '6289900009001', 'Rina', [
            'provider_location_state' => ProviderLocations::MULTIPLE, 'provider_location_note' => 'kelurahan "Bontorannu" tidak ditemukan pasti',
            'provider_location_candidates' => [$candidate('SD-LETTE', 'Lette', '90121'), $candidate('SD-X', 'Maccini', '90122')],
        ]);

        $quote = $this->quote($lead, 'Kota Makassar', 'Sulawesi Selatan');
        $this->assertSame(ShippingQuote::UNCLEAR_DESTINATION, $quote->status, 'As before: the kelurahan is asked.');
        $this->assertSame([], $quote->options);

        // Not in Everpro's list at all: CS, with the reason, and the buyer hears it is being checked (as before).
        $this->in(fn () => $lead->forceFill(['provider_location_state' => ProviderLocations::NONE, 'provider_location_candidates' => [], 'provider_location_note' => 'tidak ada lokasi yang cocok'])->save());
        $none = $this->quote($lead->fresh(), 'Kota Makassar', 'Sulawesi Selatan');
        $this->assertSame([ShippingQuote::NEEDS_ADMIN, EverproShippingRates::ADMIN_PLACE_NOT_FOUND], [$none->status, $none->adminReason]);
        $this->says('Ongkir ke alamat saya berapa kak?', '6289900009001');
        $this->assertContains(GenerateAiReply::SHIPPING_CHECK_REPLY, $this->sent());
        $this->assertSame([], $this->rates());
    }

    public function test_the_place_is_picked_when_the_postal_code_and_kecamatan_fit_exactly_one(): void
    {
        // One place of Bogor Barat under 16116 (the other is Tanah Sareal): picked, and the note says so.
        $single = $this->buyer(['kota' => 'Kota Bogor', 'kecamatan' => 'Bogor Barat', 'kelurahan' => 'Pamoyanan', 'kode_pos' => '16116']);
        $this->assertSame([ProviderLocations::EXACT, 'SD-LOJI'], [$single->provider_location_state, $single->provider_location_id]);
        $this->assertStringContainsString(ProviderLocations::AUTO_PICKED, (string) $single->provider_location_note);
        $this->assertTrue($this->quote($single)->ok());

        // Two of them under 16113: left for CS.
        $double = $this->buyer(['kota' => 'Kota Bogor', 'kecamatan' => 'Bogor Barat', 'kelurahan' => 'Curug', 'kode_pos' => '16113'], phone: '6289900002002', name: 'Bu Dua');
        $this->assertSame([ProviderLocations::EXACT, 'SD-CURUG'], [$double->provider_location_state, $double->provider_location_id], 'Its own kelurahan is found as before.');
        $loji = $this->buyer(['kota' => 'Kota Bogor', 'kecamatan' => 'Bogor Barat', 'kelurahan' => 'Loji', 'kode_pos' => '16113'], phone: '6289900002003', name: 'Bu Tiga');
        $this->assertSame([ProviderLocations::MULTIPLE, null], [$loji->provider_location_state, $loji->provider_location_id]);
        $this->assertStringNotContainsString(ProviderLocations::AUTO_PICKED, (string) $loji->provider_location_note);

        // No place for the postal code: nothing picked.
        $none = $this->buyer(['kota' => 'Kota Bogor', 'kecamatan' => 'Bogor Barat', 'kelurahan' => 'Loji', 'kode_pos' => '16999'], phone: '6289900002004', name: 'Bu Empat');
        $this->assertNotSame(ProviderLocations::EXACT, $none->provider_location_state);
        $this->assertNull($none->provider_location_id);
    }

    public function test_1290_a_kecamatan_that_does_not_fit_the_postal_code_is_flagged_for_cs_not_corrected(): void
    {
        // The form says Bogor Barat; 16340 and Pengasinan are Gunung Sindur.
        $lead = $this->buyer(['kota' => 'Kabupaten Bogor', 'kecamatan' => 'Bogor Barat', 'kelurahan' => 'Pengasinan', 'kode_pos' => '16340'], phone: '6289900001290', name: 'Rini Syachroni');

        $this->assertSame([ProviderLocations::MULTIPLE, null], [$lead->provider_location_state, $lead->provider_location_id]);
        $this->assertTrue(ProviderLocations::districtConflict($lead));
        $this->assertStringContainsString('kecamatan "Bogor Barat" tidak cocok dengan kode pos 16340 (kecamatan kode pos itu: Gunung Sindur)', (string) $lead->provider_location_note);
        $this->assertSame('Bogor Barat', $lead->shipping_address_parts['kecamatan'], 'Never corrected silently.');
        $this->assertTrue($this->in(fn () => $lead->activities()->where('type', 'note')->where('body', 'like', 'Alamat perlu dicek:%')->exists()));
        $this->assertSame(1, $this->in(fn () => DatabaseNotification::query()->where('data->title', 'like', 'Alamat perlu dicek CS%')->count()));

        // Matching the same address again tells nobody twice.
        $this->in(fn () => app(ProviderLocations::class)->match($lead->fresh()));
        $this->assertSame(1, $this->in(fn () => $lead->activities()->where('body', 'like', 'Alamat perlu dicek:%')->count()));

        // CS picks the right place; the buyer's shipping (Jawa Barat, free) never waited for it.
        $this->assertSame(0, $this->quote($lead, 'Kabupaten Bogor')->options[0]->price);
    }
}
