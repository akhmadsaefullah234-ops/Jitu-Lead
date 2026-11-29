<?php

namespace Tests\Feature;

use App\Actions\HandleInboundWhatsApp;
use App\Actions\ProvisionTenant;
use App\Ai\CodCheck;
use App\Ai\OrderConfirmation;
use App\Ai\ShopTools;
use App\Enums\AiMode;
use App\Enums\WaChannelStatus;
use App\Enums\WaChannelType;
use App\LeadForms\FormFields;
use App\Leads\AddressCheck;
use App\Leads\ChatShippingDetails;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadForm;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaChannel;
use App\Models\WaMessage;
use App\Shipping\Shipments\Shipments;
use App\Support\CurrentTenant;
use App\Support\PhoneNumber;
use App\WhatsApp\GatewayUrlGuard;
use App\WhatsApp\InboundMessage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Prompt U (30-11-2026, lead #1216): the order form writes the buyer's own RT/RW box after "RT/RW " ("RT/RW 1 rw 02"),
 * and the AI's address check refused every form that did not hold two numbers there, so the draft order was not
 * written and "Cod" got a request for the whole address. RT/RW is now read the way buyers type it, a form address is
 * judged by its parts (one rule with the lead list and resi otomatis), and only the missing part is ever asked.
 */
class FormRtRwTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $shop;

    private Property $kaos;

    private WaChannel $channel;

    /** @var list<array> Messages API responses, served in order */
    private array $ai = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->shop = app(ProvisionTenant::class)('Quicker Sport', 'quicker-sport', User::factory()->create(), 'retail');
        $this->kaos = $this->inShop(fn () => Property::create(['name' => 'Kaos Lari', 'price_from' => 89000, 'weight_grams' => 300]));
        $this->channel = $this->inShop(fn () => WaChannel::create([
            'type' => WaChannelType::Gateway, 'name' => 'GW', 'phone' => '+6281100000002',
            'status' => WaChannelStatus::Connected, 'position' => 1, 'ai_mode' => AiMode::Off,
            'credentials' => ['base_url' => 'https://gw.example.com', 'api_key' => 'k', 'signing_secret' => 's'],
        ]));

        config(['services.anthropic.key' => 'test-key', 'whatsapp.allow_private_gateway_hosts' => false]);
        GatewayUrlGuard::resolveUsing(fn (string $host) => $host === 'gw.example.com' ? ['93.184.216.34'] : []);
        Http::fake([
            'api.anthropic.com/*' => fn () => Http::response(array_shift($this->ai) ?? $this->text('Baik, Kak.')),
            'gw.example.com/*' => fn () => Http::response(['id' => 'g'.++$this->n]),
            '*' => Http::response([]),
        ]);
    }

    protected function tearDown(): void
    {
        GatewayUrlGuard::resolveUsing(null);
        parent::tearDown();
    }

    private function inShop(callable $fn): mixed
    {
        return app(CurrentTenant::class)->run($this->shop, $fn);
    }

    private function text(string $text): array
    {
        return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    private function tool(string $name, array $input = []): array
    {
        return ['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'tu_'.++$this->n, 'name' => $name, 'input' => $input]]];
    }

    /** An answer cut off: the system's own summary goes out. */
    private function cut(): array
    {
        return ['stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => 'Halo kak Sari, pesanan']]];
    }

    private function says(string $text): WaMessage
    {
        return $this->inShop(fn () => app(HandleInboundWhatsApp::class)->message($this->channel, new InboundMessage(
            'in-'.++$this->n, PhoneNumber::normalize('6281234567890'), 'text', $text, null, CarbonImmutable::now(), 'Sari',
        )));
    }

    private function last(): string
    {
        return (string) $this->inShop(fn () => WaMessage::query()->where('direction', 'out')->latest('id')->value('body'));
    }

    private function recorded(Lead $lead, string $type = 'order_recorded'): int
    {
        return $this->inShop(fn () => LeadActivity::query()->where('lead_id', $lead->id)->where('type', $type)->count());
    }

    private function switchOn(): void
    {
        $this->shop->forceFill(['ai_settings' => array_merge((array) $this->shop->fresh()->ai_settings, ['cod_check' => true])])->save();
        $this->shop->refresh();
    }

    /** A form buyer (AI off at first), with the address the order form wrote: text and parts. */
    private function formBuyer(array $parts, ?string $address = null): Lead
    {
        $this->says('Halo kak');
        $parts += ['street' => 'Jl. Sam Ratulangi', 'kelurahan' => 'Wenang Utara', 'kecamatan' => 'Wenang', 'kota' => 'Kota Manado', 'provinsi' => 'Sulawesi Utara', 'kode_pos' => '95111'];
        $enabled = ['street', 'house', 'rt_rw', 'dusun', 'landmark', 'kelurahan', 'kecamatan', 'kota', 'provinsi', 'kode_pos'];

        return $this->inShop(function () use ($parts, $address, $enabled) {
            $row = Lead::query()->firstOrFail();
            $row->forceFill([
                'name' => 'Sari', 'property_id' => $this->kaos->id, 'quantity' => 2, 'variant' => 'Hitam',
                'shipping_address' => $address ?? FormFields::address($parts, $enabled),
                'shipping_province' => 'Sulawesi Utara', 'shipping_address_parts' => $parts,
            ])->save();
            $this->channel->forceFill(['ai_mode' => AiMode::Auto])->save();

            return $row->fresh();
        });
    }

    private function formMessage(Lead $lead): string
    {
        return "Halo admin, saya Sari mau order Kaos Lari:\nVarian: Hitam\nJumlah: 2\nAlamat: {$lead->shipping_address}\nMohon info total dan ongkirnya.";
    }

    // ---- The RT/RW as buyers type it ----------------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: ?string}> what a buyer typed in the RT/RW box => the RT/RW read */
    public static function rtRwBoxes(): array
    {
        return [
            '1 rw 02 (#1216)' => ['1 rw 02', '001/002'],
            'RT/RW RT 22' => ['RT/RW RT 22', '022'],
            'RT.02/ RW. 43' => ['RT.02/ RW. 43', '002/043'],
            '003/\001' => ['003/\001', '003/001'],
            'O2/03 (letter O)' => ['O2/03', '002/003'],
            'RT only 001' => ['001', '001'],
            'RT only 01' => ['01', '001'],
            'RT only 8' => ['8', '008'],
            'RT only 36' => ['36', '036'],
            'four digits 0605' => ['0605', '006/005'],
            'usual 001/002' => ['001/002', '001/002'],
            'RT 3 RW 5' => ['RT 3 RW 5', '003/005'],
            'rt03/rw05' => ['rt03/rw05', '003/005'],
            'RW zero 01/00' => ['01/00', '001/000'],
            'empty' => ['', null],
            'dash' => ['-', null],
            'zero' => ['0', null],
            '000' => ['000', null],
            '000/000' => ['000/000', null],
            'house No 31' => ['No 31', null],
            'house No. 12 samping KTR pos' => ['No. 12 samping KTR pos', null],
        ];
    }

    #[DataProvider('rtRwBoxes')]
    public function test_the_rt_rw_box_is_read_the_way_buyers_type_it(string $typed, ?string $rtRw): void
    {
        $this->assertSame($rtRw, AddressCheck::rtRw($typed));
        $this->assertSame($rtRw !== null, AddressCheck::hasRtRw($typed));

        // As the order form writes it into the address text.
        $text = "Jl. Sam Ratulangi, RT/RW {$typed}, Kel. Wenang Utara, Kec. Wenang, Kota Manado";
        $this->assertSame($rtRw !== null, AddressCheck::textHasRtRw($text), $text);
    }

    /** @return array<string, array{0: array, 1: ?string}> form parts => the part still asked (null: complete) */
    public static function formAddresses(): array
    {
        return [
            '#1216 1 rw 02 with landmark' => [['rt_rw' => '1 rw 02', 'landmark' => 'patokan toko biru'], null],
            '#1216 1 rw 02' => [['rt_rw' => '1 rw 02'], null],
            'RT only 8' => [['rt_rw' => '8'], null],
            'RT only 001' => [['rt_rw' => '001'], null],
            'O2/03' => [['rt_rw' => 'O2/03'], null],
            '003/\001' => [['rt_rw' => '003/\001'], null],
            '0605' => [['rt_rw' => '0605'], null],
            'house No 31 in the RT/RW box' => [['rt_rw' => 'No 31'], null],
            'house No. 12 samping KTR pos in the RT/RW box' => [['rt_rw' => 'No. 12 samping KTR pos'], null],
            'no RT/RW, house number' => [['house' => '12'], null],
            'no RT/RW, landmark' => [['landmark' => 'Depan masjid'], null],
            'dusun with landmark' => [['dusun' => 'Krajan', 'landmark' => 'Depan masjid'], null],
            'nothing' => [[], 'rt_rw'],
            'dash' => [['rt_rw' => '-'], 'rt_rw'],
            'zero' => [['rt_rw' => '0'], 'rt_rw'],
            '000/000' => [['rt_rw' => '000/000'], 'rt_rw'],
            'dusun without landmark' => [['dusun' => 'Krajan'], 'landmark'],
            'dusun, RT/RW 000/000' => [['dusun' => 'Krajan', 'rt_rw' => '000/000'], 'landmark'],
        ];
    }

    #[DataProvider('formAddresses')]
    public function test_a_form_address_is_judged_by_its_parts_with_one_rule_for_the_ai_the_lead_list_and_the_resi(array $parts, ?string $gap): void
    {
        $parts += ['street' => 'Jl. Sam Ratulangi', 'kelurahan' => 'Wenang Utara', 'kecamatan' => 'Wenang', 'kota' => 'Kota Manado', 'provinsi' => 'Sulawesi Utara', 'kode_pos' => '95111'];
        $text = FormFields::address($parts, ['street', 'house', 'rt_rw', 'dusun', 'landmark', 'kelurahan', 'kecamatan', 'kota', 'provinsi', 'kode_pos']);
        $lead = (new Lead)->forceFill(['name' => 'Sari', 'phone' => '6281234567890', 'shipping_address' => $text, 'shipping_address_parts' => $parts]);

        // The AI (catat_pesanan, the COD check), with the lead's parts.
        $this->assertSame($gap, ShopTools::addressGap($text, ShopTools::addressParts($lead, $text)), $text);
        $this->assertSame($gap === null, ShopTools::orderProblem(['nama' => 'Sari', 'items' => [['varian' => 'Hitam', 'jumlah' => 1]], 'alamat' => $text], $lead) === null);
        // The lead list, Buat resi and resi otomatis.
        $this->assertSame($gap !== null, AddressCheck::needsLandmark($parts));
        $this->assertSame($gap !== null, AddressCheck::leadNeedsLandmark($text, $parts));
        $this->assertSame($gap === null, ChatShippingDetails::complete($lead));
        $this->assertSame($gap !== null, in_array(AddressCheck::MESSAGE, $this->inShop(fn () => app(Shipments::class)->leadProblems($lead)), true));
        // The address text alone (the model wrote it again) is not refused either.
        if (AddressCheck::hasRtRw($parts['rt_rw'] ?? null)) {
            $this->assertNull(ShopTools::addressProblem($text), $text);
        }
    }

    public function test_the_ai_asks_only_the_missing_part(): void
    {
        $this->assertSame(ShopTools::ASK_RT_RW, ShopTools::addressProblem('Jl. Sam Ratulangi, Kel. Wenang Utara, Kec. Wenang, Kota Manado'));
        $this->assertStringContainsString('jangan meminta ulang seluruh alamat', ShopTools::ASK_RT_RW);
        $this->assertStringContainsString('RT/RW-nya berapa kak? Kalau tidak ada RT/RW, boleh nomor rumah atau patokannya.', ShopTools::ASK_RT_RW);
        $this->assertSame(ShopTools::ASK_LANDMARK, ShopTools::addressProblem('Dusun Krajan, Desa Sukamaju, Kec. Pakis'));
        $this->assertNull(ShopTools::addressProblem('Jl. X, RT/RW No 31, Kel. Wenang Utara'), 'a house number in the RT/RW box is a house number');

        $this->assertSame(['RT/RW'], OrderConfirmation::problem(['status' => 'alamat_belum_lengkap', 'bagian' => 'rt_rw']));
        $this->assertSame(['nomor rumah atau patokan'], OrderConfirmation::problem(['status' => 'alamat_belum_lengkap', 'bagian' => 'landmark']));
        $this->assertSame(['alamat kirim'], OrderConfirmation::problem(['status' => 'alamat_belum_lengkap']), 'no address at all is still asked whole');

        $reply = $this->inShop(fn () => OrderConfirmation::fallback(null, 'cod', ['RT/RW'], $this->shop));
        $this->assertSame('Siap kak. RT/RW-nya berapa kak? Kalau tidak ada RT/RW, boleh nomor rumah atau patokannya.', $reply);
        $this->assertStringNotContainsString('alamat lengkap', $reply);
        $this->assertStringContainsString('jangan meminta ulang seluruh alamat', OrderConfirmation::missingNote(['RT/RW']));
    }

    // ---- The order form ---------------------------------------------------------------------------------------

    private function form(): LeadForm
    {
        return $this->inShop(fn () => LeadForm::create([
            'name' => 'Order', 'slug' => 'order', 'status' => 'active', 'design' => ['title' => 'Order'],
            'fields' => FormFields::normalize([
                ['key' => 'nama', 'type' => 'text', 'label' => 'Nama', 'required' => true, 'maps_to' => 'name'],
                ['key' => 'wa', 'type' => 'phone', 'label' => 'WhatsApp', 'required' => true, 'maps_to' => 'phone'],
                ['key' => 'alamat', 'type' => 'address', 'label' => 'Alamat', 'required' => true, 'maps_to' => 'shipping_address',
                    'parts' => ['street', 'house', 'rt_rw', 'dusun', 'landmark', 'kota'], 'required_parts' => ['street'], 'rules' => ['rt_or_dusun', 'landmark_if_no_rt']],
            ]),
            'submit' => ['label' => 'Pesan'], 'after_submit' => ['type' => 'message', 'message' => 'Terima kasih.'],
        ]));
    }

    public function test_the_form_tidies_the_rt_rw_box_and_never_turns_a_buyer_away_for_it(): void
    {
        $this->form();
        $sent = 0;
        $send = function (array $alamat) use (&$sent) {
            return $this->postJson('/f/quicker-sport/order', ['f' => ['nama' => 'Sari', 'wa' => '08123456789'.$sent++, 'alamat' => $alamat + ['street' => 'Jl. Sam Ratulangi', 'kota' => 'Kota Manado']]]);
        };
        $latest = fn () => $this->inShop(fn () => Lead::query()->latest('id')->first());

        foreach (['1 rw 02' => '001/002', 'O2/03' => '002/003', '8' => '008', '0605' => '006/005', '003/\001' => '003/001', 'RT.02/ RW. 43' => '002/043'] as $typed => $tidy) {
            $send(['rt_rw' => $typed])->assertOk();
            $this->assertSame($tidy, $latest()->shipping_address_parts['rt_rw'], $typed);
            $this->assertStringContainsString('RT/RW '.$tidy, $latest()->shipping_address);
        }

        // A house number typed in the RT/RW box is kept, written as a house number, and the buyer is not refused.
        $send(['rt_rw' => 'No 31'])->assertOk();
        $this->assertSame('No 31', $latest()->shipping_address_parts['rt_rw']);
        $this->assertStringNotContainsString('RT/RW', $latest()->shipping_address);
        $this->assertStringContainsString('No 31', $latest()->shipping_address);
        $this->assertFalse(AddressCheck::needsLandmark($latest()->shipping_address_parts));

        // Still refused as before: a dusun with an RT/RW of zeros and no house number or landmark.
        $send(['dusun' => 'Krajan', 'rt_rw' => '000/000'])->assertStatus(422);
    }

    // ---- Lead #1216: form, summary, "Cod" ---------------------------------------------------------------------

    public function test_lead_1216_form_summary_and_cod_get_the_cod_check_without_asking_the_address_again(): void
    {
        $this->switchOn();
        $lead = $this->formBuyer(['rt_rw' => '1 rw 02', 'landmark' => 'patokan toko biru']);
        $this->assertStringContainsString('RT/RW 1 rw 02', $lead->shipping_address);

        $this->ai = [$this->cut(), $this->cut()];
        $this->says($this->formMessage($lead));
        $this->assertStringContainsString('Pesanan sudah kami catat sebagai draft', $this->last(), 'the draft order is written from the form');
        $this->assertSame('Order masuk', $this->inShop(fn () => $lead->fresh()->stage?->name));

        $this->says('Cod');
        $check = $this->last();
        $this->assertStringStartsWith('*Konfirmasi pesanan*', $check);
        $this->assertStringContainsString('RT/RW 1 rw 02', $check);
        $this->assertStringNotContainsString('alamat lengkap', $check);

        $this->says('ok');
        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame('cod', $lead->fresh()->payment_type);
    }

    public function test_lead_1216_with_the_cod_check_off_the_model_records_the_cod_order(): void
    {
        $lead = $this->formBuyer(['rt_rw' => '1 rw 02', 'landmark' => 'patokan toko biru']);
        $this->ai = [$this->cut(), $this->cut()];
        $this->says($this->formMessage($lead));
        $this->assertStringContainsString('Pesanan sudah kami catat sebagai draft', $this->last());

        $this->ai = [
            $this->tool(ShopTools::RECORD, ['status' => 'konfirmasi', 'pembayaran' => 'cod', 'nama' => 'Sari', 'alamat' => $lead->shipping_address,
                'kota' => 'Kota Manado', 'provinsi' => 'Sulawesi Utara', 'kecamatan' => 'Wenang', 'items' => [['product_id' => $this->kaos->id, 'varian' => 'Hitam', 'jumlah' => 2]]]),
            $this->text('Siap kak, pesanan COD dicatat dan segera dikemas ya.'),
        ];
        $this->says('Cod');

        $this->assertSame(1, $this->recorded($lead));
        $this->assertStringNotContainsString('alamat lengkap', $this->last());
    }

    public function test_a_form_address_without_rt_rw_or_landmark_asks_only_that_part_with_the_way_of_paying(): void
    {
        $this->switchOn();
        $lead = $this->formBuyer([]);

        $this->ai = [$this->cut(), $this->cut()];
        $this->says($this->formMessage($lead));
        $first = $this->last();
        $this->assertStringContainsString('Rincian pesanannya', $first);
        $this->assertStringContainsString('Total: Rp', $first);
        $this->assertStringContainsString('RT/RW-nya berapa kak? Kalau tidak ada RT/RW, boleh nomor rumah atau patokannya.', $first);
        $this->assertStringContainsString('transfer atau COD', $first);
        $this->assertStringNotContainsString('alamat lengkap', $first);
        $this->assertSame(0, $this->recorded($lead, 'order_drafted') + $this->recorded($lead));

        // The model was told the order is not drafted and to ask that part only.
        $system = collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn ($r) => str_contains($r->url(), 'anthropic'))->last()->data()['system'];
        $this->assertStringContainsString('PESANAN DARI FORMULIR BELUM DICATAT', is_string($system) ? $system : json_encode($system, JSON_UNESCAPED_UNICODE));

        // "Cod" before the RT/RW: only the RT/RW is asked, never the whole address, and nothing is recorded.
        $this->says('Cod');
        $this->assertSame('Siap kak. RT/RW-nya berapa kak? Kalau tidak ada RT/RW, boleh nomor rumah atau patokannya.', $this->last());
        $this->assertSame(0, $this->recorded($lead));
        $this->assertSame(0, $this->recorded($lead, CodCheck::SENT));
    }
}
