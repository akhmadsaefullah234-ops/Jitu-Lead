<?php

namespace Tests\Feature;

use App\Actions\GenerateAiReply;
use App\Actions\HandleInboundWhatsApp;
use App\Actions\ProvisionTenant;
use App\Ai\AdminAmounts;
use App\Ai\AiSettings;
use App\Ai\ReplySignals;
use App\Ai\ShopTools;
use App\Enums\AiMode;
use App\Enums\MessageStatus;
use App\Enums\WaChannelStatus;
use App\Enums\WaChannelType;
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
use Tests\TestCase;

/**
 * Prompt AE (30-11-2026, lead #1251): the flow from before #154 stays, with one fix. When an admin already wrote the
 * shipping cost or total by hand (Inbox or phone) after the order started, and the order is not recorded or linked,
 * the AI never says "ongkir sedang dicek" again (App\Ai\AdminAmounts): a plain yes gets one "pesanannya kami proses",
 * other messages are answered as usual but never with another shipping cost or total. Chats without such a message
 * are unchanged.
 */
class AdminAmountsTest extends TestCase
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

    /** @var list<array> what the AI was sent, oldest first */
    private array $aiRequests = [];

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
            'api.anthropic.com/*' => function (Request $r) {
                $this->aiCalls++;
                $this->aiRequests[] = $r->data();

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

    /** What the AI was last sent, as one text (system prompt, chat and tools). */
    private function lastPrompt(): string
    {
        return json_encode(end($this->aiRequests), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return list<string> the tools the AI was last offered */
    private function lastTools(): array
    {
        return array_column((array) (end($this->aiRequests)['tools'] ?? []), 'name');
    }

    private function text(string $answer): array
    {
        return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $answer]]];
    }

    private const DETAILS = "Baik kak, rinciannya:\nTas Badminton Hitam x1 Rp199.000\nOngkir JNE Rp44.000\nDiskon ongkir Rp30.000\nTotal: Rp213.000 (COD)";

    private function silent(): array
    {
        return ['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'tu_'.++$this->n, 'name' => ReplySignals::SILENT_TOOL, 'input' => []]]];
    }

    private function agreedReplies(): int
    {
        return count(array_filter($this->sent(), fn ($b) => $b === AdminAmounts::AGREED_REPLY));
    }

    public function test_1251_a_yes_thirty_minutes_after_the_admins_details_gets_one_short_reply_and_no_second_check(): void
    {
        $lead = $this->buyer();

        // 11:06 the buyer asks; Everpro cannot price NTT: "sedang dicek", handed to CS (as before #154).
        CarbonImmutable::setTestNow(now()->addMinutes(6));
        $this->says('Ongkir ke alamat saya berapa kak? COD');
        $this->assertSame(1, $this->checkReplies());

        // 11:12 the admin writes the details by hand in the Inbox.
        CarbonImmutable::setTestNow(now()->addMinutes(6));
        $this->csWrites($lead, self::DETAILS);
        $calls = $this->aiCalls;

        // 11:44 "Iyah sudah sesuai": one short reply, no model, no "sedang dicek", no handoff.
        CarbonImmutable::setTestNow(now()->addMinutes(32));
        $before = count($this->sent());
        $yes = $this->says('Iyah sudah sesuai');

        $this->assertSame([AdminAmounts::AGREED_REPLY], array_slice($this->sent(), $before));
        $this->assertSame(1, $this->checkReplies());
        $this->assertSame($calls, $this->aiCalls, 'The model is not needed for it.');
        $this->assertSame(AiDraft::SENT, $this->draftFor($yes)->status);
        $this->assertSame([], $this->activities($lead, 'order_recorded'), 'Nothing is recorded by the AI.');

        // A second yes is answered by the model as usual (here: nothing to say), never a second short reply or a check.
        $this->ai = [$this->silent()];
        $ok = $this->says('ok kak');
        $this->assertSame(1, $this->agreedReplies());
        $this->assertSame(1, $this->checkReplies());
        $this->assertNotSame(AiDraft::HANDOFF, $this->draftFor($ok)?->status);
        $this->assertStringContainsString('RINCIAN DARI ADMIN', $this->lastPrompt());
        $this->assertStringContainsString('Total: Rp213.000', $this->lastPrompt());
        $this->assertNotContains(ShopTools::CHECK, $this->lastTools(), 'Nothing is priced again.');
        $this->assertNotContains(ShopTools::RECORD, $this->lastTools());
    }

    public function test_1251_three_days_later_the_admins_amounts_still_hold(): void
    {
        $lead = $this->buyer();
        $this->says('Ongkir ke alamat saya berapa kak? COD');
        $this->csWrites($lead, self::DETAILS, true);

        CarbonImmutable::setTestNow(now()->addDays(3));
        $this->ai = [$this->text('Bahannya polyester tebal kak, totalnya tetap Rp213.000 ya.')];
        $this->says('Kak bahannya apa? totalnya berapa?');
        $this->assertSame('Bahannya polyester tebal kak, totalnya tetap Rp213.000 ya.', last($this->sent()));

        $this->says('iya sudah sesuai kak');
        $this->assertSame(AdminAmounts::AGREED_REPLY, last($this->sent()));
        $this->assertSame(1, $this->checkReplies());
    }

    public function test_an_answer_with_another_amount_goes_to_cs_and_a_checking_answer_is_written_again(): void
    {
        $lead = $this->buyer();
        $this->says('Ongkir ke alamat saya berapa kak?');
        $this->csWrites($lead, self::DETAILS);
        CarbonImmutable::setTestNow(now()->addMinutes(30));
        $checks = $this->checkReplies();

        // "Sedang dicek" is written again from the admin's numbers.
        $this->ai = [$this->text('Ongkirnya sedang kami cek dulu ya kak.'), $this->text('Ongkirnya Rp44.000 kak, sudah termasuk di total Rp213.000.')];
        $this->says('Ongkirnya berapa kak?');
        $this->assertSame('Ongkirnya Rp44.000 kak, sudah termasuk di total Rp213.000.', last($this->sent()));
        $this->assertStringContainsString(AdminAmounts::CHECKING_NOTE, $this->lastPrompt());
        $this->assertSame($checks, $this->checkReplies());

        // Another total: nothing is sent, CS takes it.
        $before = $this->sent();
        $this->ai = [$this->text('Totalnya Rp243.000 kak.')];
        $other = $this->says('Totalnya berapa kak?');
        $this->assertSame($before, $this->sent());
        $this->assertSame(AiDraft::HANDOFF, $this->draftFor($other)->status);
        $this->assertStringContainsString(AdminAmounts::DIFFERENT_REASON, $this->draftFor($other)->reason);
    }

    public function test_a_recorded_order_or_a_new_order_ends_the_admins_amounts(): void
    {
        $lead = $this->buyer();
        $this->csWrites($lead, 'Ongkirnya Rp44.000 kak, total Rp213.000');
        $this->assertNotNull($this->held($lead));
        $this->assertNull($this->held($lead, 'Halo admin, saya Yosef mau order Tas Badminton warna Merah 1 pcs'), 'A form order message starts a new order.');

        CarbonImmutable::setTestNow(now()->addMinute());
        $this->in(fn () => $lead->activities()->create(['type' => 'order_recorded', 'body' => 'Pesanan tercatat']));
        $this->assertNull($this->held($lead));

        // A new order after the recorded one: the admin's next amounts hold again.
        CarbonImmutable::setTestNow(now()->addMinute());
        $this->csWrites($lead, 'Untuk pesanan kedua total Rp400.000 ya kak');
        $this->assertSame([400000], $this->held($lead)['amounts'] ?? null);
    }

    public function test_without_the_admins_amounts_the_chat_behaves_as_before(): void
    {
        $lead = $this->buyer();
        // A person writing without a shipping cost or total changes nothing.
        $this->csWrites($lead, 'Baik kak, ditunggu ya');
        $this->assertNull($this->held($lead));

        CarbonImmutable::setTestNow(now()->addMinutes(10));
        $this->says('Ongkir ke alamat saya berapa kak? COD');
        $this->assertSame(1, $this->checkReplies(), 'Everpro cannot price it: "sedang dicek" as before #154.');
    }

    public function test_reading_the_admins_amounts(): void
    {
        $this->assertSame([44000, 213000], AdminAmounts::named(self::DETAILS), '"Diskon ongkir" is the discount.');
        $this->assertSame([350000], AdminAmounts::named('Kak, untuk 2 tas jadi total Rp350.000 ya, sudah termasuk ongkir'));
        $this->assertSame([45000], AdminAmounts::named('ongkirnya 45rb kak'));
        $this->assertSame([], AdminAmounts::named('Ongkir ke alamat kakak kami cek dulu ya'));
        $this->assertSame([], AdminAmounts::named('Harga tasnya Rp199.000'));
        $this->assertTrue(AdminAmounts::saysChecking(GenerateAiReply::SHIPPING_CHECK_REPLY));
        $this->assertTrue(AdminAmounts::saysChecking('Ongkirnya masih kami cek ya kak'));
        $this->assertFalse(AdminAmounts::saysChecking('Ongkirnya Rp44.000 kak.'));
        $this->assertTrue(AdminAmounts::agrees('Iyah sudah sesuai'));
        $this->assertTrue(AdminAmounts::agrees('ok'));
        $this->assertFalse(AdminAmounts::agrees('iya tapi warnanya merah?'));
    }

    private function held(Lead $lead, string $text = ''): ?array
    {
        return $this->in(fn () => AdminAmounts::current($lead->fresh(), WaConversation::query()->where('lead_id', $lead->id)->firstOrFail(), $text));
    }
}
