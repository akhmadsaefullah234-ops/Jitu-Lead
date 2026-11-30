<?php

namespace Tests\Feature;

use App\Actions\GenerateAiReply;
use App\Actions\HandleInboundWhatsApp;
use App\Actions\ProvisionTenant;
use App\Ai\AiSettings;
use App\Ai\CsDetails;
use App\Ai\CsHold;
use App\Ai\DuplicateOrder;
use App\Automation\RetailStages;
use App\Enums\AiMode;
use App\Enums\MessageStatus;
use App\Enums\WaChannelStatus;
use App\Enums\WaChannelType;
use App\Filament\Pages\Inbox;
use App\Models\AiDraft;
use App\Models\CarrierAccount;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaChannel;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Shipping\Shipments\ProviderLocations;
use App\Support\CurrentTenant;
use App\Support\PhoneNumber;
use App\WhatsApp\GatewayUrlGuard;
use App\WhatsApp\InboundMessage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Prompt AB (30-11-2026, lead #1251): once the AI handed an order to CS over shipping and CS answered, or CS wrote
 * the order's details with a total, the AI sends nothing for that order until CS hands it back, the order closes
 * and a new one starts, or the hold's hours pass (24 unless set). "Ongkir sedang dicek" goes out once per handover.
 * A yes to CS's details is marked for CS with the total. A second lead with the same form name and address from
 * another number (#1252) is marked "Kemungkinan ganda" and the AI does not process it without CS.
 */
class CsHoldTest extends TestCase
{
    use RefreshDatabase;

    private const BUYER = '6289900005678';

    private Tenant $shop;

    private Property $tas;

    private WaChannel $channel;

    /** 'ok' or 'timeout' (Everpro cannot price the destination). */
    private string $everpro = 'timeout';

    /** @var list<array> */
    private array $ai = [];

    private int $aiCalls = 0;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 11:00', 'Asia/Jakarta'));
        $this->shop = app(ProvisionTenant::class)('Quicker Sport', 'quicker-sport', User::factory()->create(), 'retail');
        $this->tas = $this->in(fn () => Property::create(['name' => 'Tas Badminton', 'price_from' => 199000, 'weight_grams' => 300]));

        config(['services.anthropic.key' => 'test-key', 'whatsapp.allow_private_gateway_hosts' => false]);
        GatewayUrlGuard::resolveUsing(fn (string $host) => $host === 'gw.example.com' ? ['93.184.216.34'] : []);
        Http::fake([
            'client-api-sandbox.everpro.id/*' => fn (Request $r) => $this->everproAnswer($r),
            'api.anthropic.com/*' => function () {
                $this->aiCalls++;

                return Http::response(array_shift($this->ai) ?? ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Baik, Kak.']]]);
            },
            'gw.example.com/*' => fn () => Http::response(['id' => 'g'.++$this->n]),
        ]);
        $this->in(fn () => CarrierAccount::query()->create([
            'provider' => 'everpro', 'sandbox' => true, 'credentials' => ['client_key' => 'ck', 'client_secret' => 'cs'],
            'settings' => ['origin_id' => 'SD-ORIGIN', 'origin_postal' => '17540', 'service' => 'JNE REG', 'shipment_type' => 'PICKUP'],
        ]));
        $this->channel = $this->in(fn () => WaChannel::create([
            'type' => WaChannelType::Gateway, 'name' => 'GW', 'phone' => '+6281100000002', 'status' => WaChannelStatus::Connected, 'position' => 1,
            'ai_mode' => AiMode::Off, 'credentials' => ['base_url' => 'https://gw.example.com', 'api_key' => 'k', 'signing_secret' => 's'],
        ]));
    }

    protected function tearDown(): void
    {
        GatewayUrlGuard::resolveUsing(null);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function in(callable $fn): mixed
    {
        return app(CurrentTenant::class)->run($this->shop, $fn);
    }

    private function everproAnswer(Request $r)
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);

        if ($path === '/auth/v1/token') {
            return Http::response(['data' => ['token' => 'tok', 'expires' => 86400]]);
        }

        if ($this->everpro === 'timeout') {
            throw new ConnectionException('cURL error 28: Operation timed out after 3000 milliseconds');
        }

        return Http::response(['data' => ['regular' => []]]);
    }

    private function says(string $text, string $phone = self::BUYER, string $name = 'Yosef'): WaMessage
    {
        return $this->in(fn () => app(HandleInboundWhatsApp::class)->message($this->channel, new InboundMessage(
            'in-'.++$this->n, PhoneNumber::normalize($phone), 'text', $text, null, CarbonImmutable::now(), $name,
        )));
    }

    /** #1251: a COD buyer in Kab. Manggarai (NTT) whose shipping Everpro cannot price; the AI answers automatically. */
    private function buyer(string $phone = self::BUYER, string $name = 'Yosef Nahak'): Lead
    {
        $this->says('Halo kak', $phone);

        return $this->in(function () use ($phone, $name) {
            $lead = Lead::query()->where('phone', PhoneNumber::normalize($phone))->firstOrFail();
            $lead->forceFill(['name' => $name, 'property_id' => $this->tas->id, 'quantity' => 1, 'variant' => 'Hitam', 'shipping_province' => 'Nusa Tenggara Timur',
                'shipping_address' => 'Jl. Ahmad Yani No. 7, RT 001/RW 002, Kel. Wali, Kec. Langke Rembong, Kab. Manggarai, Nusa Tenggara Timur 86511',
                'shipping_address_parts' => ['kota' => 'Kab. Manggarai', 'kecamatan' => 'Langke Rembong', 'kelurahan' => 'Wali', 'kode_pos' => '86511', 'provinsi' => 'Nusa Tenggara Timur']])->save();
            $lead->forceFill(['provider_location_state' => ProviderLocations::EXACT, 'provider_location_id' => 'SD-WALI', 'provider_location_label' => 'Wali, Langke Rembong, Kab. Manggarai',
                'provider_location_candidates' => [['id' => 'SD-WALI', 'subDistrict' => 'Wali', 'district' => 'Langke Rembong', 'city' => 'Kab. Manggarai', 'province' => 'Nusa Tenggara Timur', 'postalCode' => '86511']],
                'provider_location_key' => ProviderLocations::key($lead)])->save();
            $this->channel->forceFill(['ai_mode' => AiMode::Auto])->save();

            return $lead->fresh();
        });
    }

    /** CS writes in the chat (the Inbox, or WhatsApp on the phone): the usual short agent pause starts. */
    private function csWrites(Lead $lead, string $text, bool $fromPhone = false): WaMessage
    {
        return $this->in(function () use ($lead, $text, $fromPhone) {
            $conversation = WaConversation::query()->where('lead_id', $lead->id)->firstOrFail();
            $message = $conversation->messages()->create(['channel_id' => $this->channel->id, 'direction' => 'out', 'type' => 'text', 'body' => $text,
                'status' => MessageStatus::Sent, 'sent_at' => now(), 'origin' => $fromPhone ? null : 'agent', 'from_phone' => $fromPhone]);
            $conversation->pauseAiFor(AiSettings::of($this->shop->fresh())->agentPauseSeconds());

            return $message;
        });
    }

    /** @return list<string> what went to the buyer, oldest first */
    private function sent(): array
    {
        return $this->in(fn () => WaMessage::query()->where('direction', 'out')->where(fn ($q) => $q->whereNull('origin')->orWhere('origin', '!=', 'agent'))
            ->where('from_phone', false)->orderBy('id')->pluck('body')->all());
    }

    private function draftFor(WaMessage $message): ?AiDraft
    {
        return $this->in(fn () => AiDraft::query()->where('message_id', $message->id)->first());
    }

    private function activities(Lead $lead, string $type): array
    {
        return $this->in(fn () => LeadActivity::query()->where('lead_id', $lead->id)->where('type', $type)->orderBy('id')->get()->all());
    }

    private function checkReplies(): int
    {
        return count(array_filter($this->sent(), fn ($b) => $b === GenerateAiReply::SHIPPING_CHECK_REPLY));
    }

    private const DETAILS = "Baik kak, rinciannya:\nTas Badminton Hitam x1 Rp199.000\nOngkir JNE Rp44.000\nDiskon ongkir Rp30.000\nTotal: Rp213.000 (COD)";

    public function test_1251_after_cs_details_the_buyers_yes_gets_no_ai_reply_and_is_marked_for_cs_with_the_total(): void
    {
        $lead = $this->buyer();

        // 11:06 the buyer asks; Everpro cannot price it: "sedang dicek", handed to CS.
        CarbonImmutable::setTestNow(now()->addMinutes(6));
        $this->says('Ongkir ke alamat saya berapa kak? COD');
        $this->assertSame(1, $this->checkReplies());
        $this->assertCount(1, $this->activities($lead, CsHold::OPENED));

        // Asked again before CS answers: handed over again, the check is not repeated.
        $again = $this->says('Ongkirnya berapa kak ke alamat saya?');
        $this->assertSame(1, $this->checkReplies(), 'Sekali per serah-terima.');
        $this->assertStringContainsString('sudah diberi tahu ongkir sedang dicek', (string) $this->draftFor($again)?->reason);
        $this->assertCount(1, $this->activities($lead, CsHold::OPENED), 'Still the same handover.');

        // 11:12 CS writes the details by hand.
        CarbonImmutable::setTestNow(now()->addMinutes(6));
        $this->csWrites($lead, self::DETAILS);
        $before = $this->sent();
        $calls = $this->aiCalls;

        // 11:44 "Iyah sudah sesuai", 32 minutes later and long after the agent pause: nothing goes out.
        CarbonImmutable::setTestNow(now()->addMinutes(32));
        $yes = $this->says('Iyah sudah sesuai');

        $this->assertSame($before, $this->sent(), 'No AI reply, no second "sedang dicek".');
        $this->assertSame($calls, $this->aiCalls, 'The model is not even asked.');
        $this->assertSame(AiDraft::HANDOFF, $this->draftFor($yes)->status);
        $this->assertStringStartsWith(CsHold::AGREED_LABEL, $this->draftFor($yes)->reason);
        [$agreed] = $this->activities($lead, CsHold::AGREED);
        $this->assertSame(['total' => 213000, 'ongkir' => 44000, 'diskon' => 30000], array_intersect_key($agreed->meta, array_flip(['total', 'ongkir', 'diskon'])), '"Diskon ongkir" is the discount.');
        $this->assertSame(['total' => 213000, 'ongkir' => 44000, 'diskon' => 30000], $this->in(fn () => CsHold::suggestion($lead->fresh())));
        $this->assertSame([$lead->id => CsHold::AGREED_LABEL], $this->in(fn () => CsHold::waitingRecord(collect([$lead->id]))));

        // 3 hours later the buyer writes again: still CS's, nothing goes out.
        CarbonImmutable::setTestNow(now()->addHours(3));
        $later = $this->says('Kak kapan dikirim ya');
        $this->assertSame($before, $this->sent());
        $this->assertSame(CsHold::HELD_REASON, $this->draftFor($later)->reason);
        $this->assertSame($calls, $this->aiCalls);
    }

    public function test_the_hold_ends_after_the_settings_hours_from_the_last_cs_message(): void
    {
        $lead = $this->buyer();
        $this->says('Ongkir ke alamat saya berapa kak?');
        $this->csWrites($lead, 'Ongkirnya kami cek dulu ya kak', true);

        CarbonImmutable::setTestNow(now()->addHours(23));
        $this->says('Kak?');
        $this->assertNotContains('Baik, Kak.', $this->sent());

        // 24 hours after CS's last message the AI answers again.
        CarbonImmutable::setTestNow(now()->addHours(2));
        $this->everpro = 'ok';
        $this->says('Halo kak, ada warna lain?');
        $this->assertContains('Baik, Kak.', $this->sent());

        // An agency that set 3 hours.
        $this->in(fn () => $this->shop->forceFill(['ai_settings' => ['cs_hold_hours' => 3]])->save());
        $this->assertSame(3, AiSettings::of($this->shop->fresh())->csHoldHours());
        $this->assertSame(3, AiSettings::fromForm(['cs_hold_hours' => 3])['cs_hold_hours']);
        $this->assertSame(CsHold::DEFAULT_HOURS, AiSettings::of(null)->csHoldHours());
    }

    public function test_before_cs_answers_the_ai_still_answers_other_questions(): void
    {
        $lead = $this->buyer();
        $this->says('Ongkir ke alamat saya berapa kak?');
        $this->assertNull($this->in(fn () => CsHold::locked($lead->fresh())), 'Not locked until a person answers.');

        $this->says('Bahannya apa kak?');
        $this->assertContains('Baik, Kak.', $this->sent());
    }

    public function test_cs_hands_the_chat_back_to_the_ai_from_the_inbox(): void
    {
        $lead = $this->buyer();
        $this->says('Ongkir ke alamat saya berapa kak?');
        $this->csWrites($lead, self::DETAILS);
        $this->actingInTenant($this->adminOf($this->shop), $this->shop);

        $page = Livewire::test(Inbox::class)->call('open', $lead->id)->assertSee('CS menangani pesanan ini')->assertSee('Serahkan kembali ke AI');
        $page->call('releaseToAi')->assertNotified('Chat diserahkan kembali ke AI');

        $this->assertNull($this->in(fn () => CsHold::current($lead->fresh())));
        $this->assertNull($this->in(fn () => WaConversation::query()->where('lead_id', $lead->id)->value('ai_paused_until')), 'The agent pause ends too.');
        $this->everpro = 'ok';
        $this->says('Ada warna merah kak?');
        $this->assertContains('Baik, Kak.', $this->sent());

        // A new handover after the release: "sedang dicek" may go out once more.
        $this->everpro = 'timeout';
        $this->says('Ongkir ke alamat saya berapa kak?');
        $this->assertSame(2, $this->checkReplies());
    }

    public function test_a_closed_order_ends_the_hold_only_when_a_new_order_starts(): void
    {
        $lead = $this->buyer();
        $this->says('Ongkir ke alamat saya berapa kak?');
        $this->csWrites($lead, self::DETAILS);
        CarbonImmutable::setTestNow(now()->addMinutes(30));
        $this->in(fn () => $lead->fresh()->forceFill(['stage_id' => (new RetailStages)->stage(RetailStages::SHIPPING)->id, 'stage_entered_at' => now()])->save());

        // The parcel is on its way; a thank-you is still left to CS.
        CarbonImmutable::setTestNow(now()->addMinutes(5));
        $thanks = $this->says('Makasih kak');
        $this->assertSame(CsHold::HELD_REASON, $this->draftFor($thanks)->reason);
        $this->assertCount(0, $this->activities($lead, CsHold::AGREED), 'A closed order is not marked to record again.');

        // A new order (the form's message) is the AI's again.
        $form = 'Halo admin, saya Yosef mau order Tas Badminton warna Merah 1 pcs';
        $this->assertNull($this->in(fn () => CsHold::current($lead->fresh(), $form)));
        $this->assertNotNull($this->in(fn () => CsHold::current($lead->fresh(), 'ok kak')));
        $new = $this->says($form);
        $this->assertNotSame(CsHold::HELD_REASON, $this->draftFor($new)?->reason);

        // So is a new draft order recorded after the closing.
        $this->in(fn () => $lead->activities()->create(['type' => 'order_draft', 'body' => 'Pesanan baru (draft)']));
        $this->assertNull($this->in(fn () => CsHold::current($lead->fresh(), 'ok kak')));
    }

    public function test_cs_details_with_a_total_outside_shipping_also_keep_the_ai_out(): void
    {
        $this->everpro = 'ok';
        $lead = $this->buyer();
        $this->csWrites($lead, 'Kak, untuk 2 tas jadi total Rp350.000 ya, sudah termasuk ongkir', true);
        $before = $this->sent();

        CarbonImmutable::setTestNow(now()->addMinutes(30));
        $yes = $this->says('ok kak lanjut');

        $this->assertSame($before, $this->sent());
        $this->assertSame(CsHold::AGREED_LABEL.' (total Rp350.000)', $this->draftFor($yes)->reason);
        $this->assertSame(350000, $this->activities($lead, CsHold::AGREED)[0]->meta['total']);

        // A CS message without a total is the usual short pause only.
        $other = $this->buyer('6289900005679', 'Agnes Bria');
        $this->csWrites($other, 'Siap kak, ditunggu ya');
        CarbonImmutable::setTestNow(now()->addMinutes(30));
        $this->says('Bahannya apa kak?', '6289900005679');
        $this->assertSame('Baik, Kak.', last($this->sent()));
    }

    public function test_1252_a_second_lead_with_the_same_name_and_address_from_another_number_is_marked_and_not_processed(): void
    {
        $this->everpro = 'ok';
        $first = $this->buyer();
        $second = $this->buyer('6281377778888');
        $before = count($this->sent());

        $this->says('Halo kak, saya mau order Tas Badminton Hitam 1', '6281377778888');

        $this->assertCount($before, $this->sent(), 'The AI does not process the second order.');
        [$mark] = $this->activities($second, DuplicateOrder::FLAGGED);
        $this->assertSame($first->id, $mark->meta['lead_id']);
        $this->assertSame([], $this->activities($first, DuplicateOrder::FLAGGED), 'Only the later lead is marked.');
        $this->assertSame([$second->id => DuplicateOrder::LABEL], $this->in(fn () => DuplicateOrder::marks([$first->id, $second->id])));
        $this->assertSame(2, $this->in(fn () => Lead::query()->count()), 'Never merged.');

        // CS says it is a separate order: the AI goes on.
        $this->in(fn () => CsHold::release($second->fresh()));
        $this->says('Jadi kak?', '6281377778888');
        $this->assertCount($before + 1, $this->sent());
        $this->assertSame([], $this->in(fn () => DuplicateOrder::marks([$second->id])));

        // Another name, or another address, is no duplicate.
        $this->in(function () use ($first) {
            $other = $first->replicate()->forceFill(['phone' => '+6281399990000', 'name' => 'Maria Nahak']);
            $other->save();
            $this->assertNull(DuplicateOrder::of($other));
            $moved = $first->replicate()->forceFill(['phone' => '+6281399990001', 'shipping_address' => 'Jl. Pemuda No. 3, Kel. Mbaumuku, Kec. Langke Rembong, Kab. Manggarai']);
            $moved->save();
            $this->assertNull(DuplicateOrder::of($moved));
        });
    }

    public function test_amounts_are_read_only_when_clear(): void
    {
        $this->assertSame(['total' => 213000, 'ongkir' => 44000, 'diskon' => null], CsDetails::read("Ongkir Rp44.000\nTotal: Rp 213.000"));
        $this->assertSame(213000, CsDetails::total('TOTAL : Rp. 213.000,-'));
        $this->assertSame(213000, CsDetails::total('total bayar 213rb ya kak'));
        $this->assertSame(1250000, CsDetails::total('Total 1.250.000'));
        $this->assertNull(CsDetails::total('Total 2 pcs ya kak'), 'A count is not money.');
        $this->assertNull(CsDetails::total('Total Rp200.000 atau total Rp213.000'), 'Two totals: not clear.');
        $this->assertSame(213000, CsDetails::total('Total Rp213.000, sekali lagi total Rp213.000'));
        $this->assertNull(CsDetails::total('Baik kak ditunggu'));
        $this->assertSame(['total' => 300000, 'ongkir' => 20000, 'diskon' => 15000], CsDetails::read('Ongkir 20rb, potongan ongkir 15rb, total 2 pcs Rp300.000'));
        $this->assertNull(CsDetails::read('Ongkir JNE ke alamat kakak sedang dicek, nanti totalnya kami kabari, ada 3 pilihan Rp20.000')['ongkir']);

        $this->assertTrue(CsHold::agrees('Iyah sudah sesuai'));
        $this->assertTrue(CsHold::agrees('iya kak sesuai'));
        $this->assertTrue(CsHold::agrees('Ok lanjut kak'));
        $this->assertFalse(CsHold::agrees('Kak kapan dikirim ya'));
        $this->assertFalse(CsHold::agrees('iya tapi warnanya merah?'));
    }
}
