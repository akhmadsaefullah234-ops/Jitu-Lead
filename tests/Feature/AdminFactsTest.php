<?php

namespace Tests\Feature;

use App\Actions\GenerateAiReply;
use App\Actions\HandleInboundWhatsApp;
use App\Actions\ProvisionTenant;
use App\Ai\AdminFacts;
use App\Ai\AiSettings;
use App\Ai\ConversationHistory;
use App\Ai\CsDetails;
use App\Ai\CsHold;
use App\Ai\DuplicateOrder;
use App\Ai\ReplySignals;
use App\Ai\ShopTools;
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
 * Prompt AD (30-11-2026, lead #1251), replacing the CS hold of Prompt AB: the AI reads the whole chat with each
 * message marked by its sender, and the order details an admin wrote by hand are the order's facts (App\Ai\AdminFacts).
 * After the usual agent pause the AI answers from them: a yes gets one short reply and the mark "Pembeli setuju",
 * a question is answered with the admin's numbers, a change goes to CS. Nothing recomputes the shipping or says it is
 * being checked while they hold, and they do not expire with time. A second lead with the same form name and
 * address from another number (#1252) is still marked "Kemungkinan ganda".
 */
class AdminFactsTest extends TestCase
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

    public function test_1251_after_the_admins_details_a_yes_gets_one_short_reply_and_never_the_shipping_check(): void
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

        // 11:12 the admin writes the details by hand.
        CarbonImmutable::setTestNow(now()->addMinutes(6));
        $this->csWrites($lead, self::DETAILS);
        $calls = $this->aiCalls;

        // 11:44 "Iyah sudah sesuai", 32 minutes later: one short reply, no second "sedang dicek".
        CarbonImmutable::setTestNow(now()->addMinutes(32));
        $before = count($this->sent());
        $yes = $this->says('Iyah sudah sesuai');

        $this->assertSame([AdminFacts::AGREED_REPLY], array_slice($this->sent(), $before));
        $this->assertSame(1, $this->checkReplies());
        $this->assertSame($calls, $this->aiCalls, 'The model is not needed for it.');
        $this->assertSame(AiDraft::SENT, $this->draftFor($yes)->status);
        [$agreed] = $this->activities($lead, AdminFacts::AGREED);
        $this->assertSame(['total' => 213000, 'ongkir' => 44000, 'diskon' => 30000, 'pembayaran' => 'cod'],
            array_intersect_key($agreed->meta, array_flip(['total', 'ongkir', 'diskon', 'pembayaran'])), '"Diskon ongkir" is the discount.');
        // Prompt AC: the suggestion carries the shipping the buyer pays, Rp44.000 minus the Rp30.000 shipping discount.
        $this->assertSame(['total' => 213000, 'diskon' => 30000, 'ongkir' => 14000], $this->in(fn () => AdminFacts::suggestion($lead->fresh())));
        $this->assertSame([$lead->id => AdminFacts::AGREED_LABEL], $this->in(fn () => AdminFacts::waitingRecord(collect([$lead->id]))));
        $this->assertSame([], $this->activities($lead, 'order_recorded'), 'CS records the order: no Purchase from the AI.');

        // A second yes is no second "pesanannya kami proses" and no second mark.
        $this->ai = [['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'tu_1', 'name' => ReplySignals::SILENT_TOOL, 'input' => []]]]];
        $this->says('ok kak');
        $this->assertCount(1, array_filter($this->sent(), fn ($b) => $b === AdminFacts::AGREED_REPLY));
        $this->assertCount(1, $this->activities($lead, AdminFacts::AGREED));
        $this->assertStringContainsString('SUDAH menyetujui', $this->lastPrompt());
    }

    public function test_a_product_question_after_the_details_is_answered_with_the_admins_numbers_and_no_shipping_tools(): void
    {
        $lead = $this->buyer();
        $this->says('Ongkir ke alamat saya berapa kak?');
        $this->csWrites($lead, self::DETAILS);
        $checks = $this->checkReplies();

        CarbonImmutable::setTestNow(now()->addMinutes(30));
        $this->ai = [$this->text('Bahannya polyester tebal kak, totalnya tetap Rp213.000 ya.')];
        $this->says('Bahannya apa kak? Totalnya jadi berapa?');

        $this->assertSame('Bahannya polyester tebal kak, totalnya tetap Rp213.000 ya.', last($this->sent()));
        $this->assertSame($checks, $this->checkReplies());
        $this->assertStringContainsString('RINCIAN PESANAN DARI ADMIN', $this->lastPrompt());
        $this->assertStringContainsString('Total: Rp213.000', $this->lastPrompt());
        $this->assertNotContains(ShopTools::CHECK, $this->lastTools(), 'Nothing is priced again.');
        $this->assertNotContains(ShopTools::RECORD, $this->lastTools());
        $this->assertContains(ReplySignals::HANDOFF_TOOL, $this->lastTools());

        // An answer with another total is written again; a second one goes to CS.
        $this->ai = [$this->text('Totalnya Rp243.000 kak.'), $this->text('Totalnya Rp243.000 kak.')];
        $other = $this->says('Totalnya berapa kak?');
        $this->assertNotSame('Totalnya Rp243.000 kak.', last($this->sent()));
        $this->assertSame(AiDraft::HANDOFF, $this->draftFor($other)->status);
        $this->assertStringContainsString('berbeda dari rincian admin', $this->draftFor($other)->reason);

        // "Ongkir sedang dicek" is never said while the details hold.
        $this->ai = [$this->text('Ongkirnya sedang kami cek dulu ya kak.'), $this->text('Ongkirnya Rp44.000 kak, sudah termasuk di total Rp213.000.')];
        $this->says('Ongkirnya berapa kak?');
        $this->assertSame('Ongkirnya Rp44.000 kak, sudah termasuk di total Rp213.000.', last($this->sent()));
        $this->assertStringContainsString(AdminFacts::CHECKING_NOTE, $this->lastPrompt());
        $this->assertSame($checks, $this->checkReplies());
    }

    public function test_a_change_to_the_order_goes_to_cs(): void
    {
        $lead = $this->buyer();
        $this->csWrites($lead, self::DETAILS);
        CarbonImmutable::setTestNow(now()->addMinutes(10));
        $before = $this->sent();

        $this->ai = [['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'tu_1', 'name' => ReplySignals::HANDOFF_TOOL, 'input' => ['alasan' => 'Pembeli ganti warna']]]]];
        $change = $this->says('Kak warnanya ganti merah ya');

        $this->assertSame($before, $this->sent());
        $this->assertSame(AiDraft::HANDOFF, $this->draftFor($change)->status);
        $this->assertStringContainsString('menawar harga', $this->lastPrompt(), 'The model is told to hand changes, bargaining and complaints to CS.');
        $this->assertSame([], $this->activities($lead, AdminFacts::AGREED), 'A change is no yes.');
        $this->assertFalse(AdminFacts::agrees('iya tapi warnanya merah?'));
    }

    public function test_details_written_on_the_phone_count_and_every_message_is_marked_by_its_sender(): void
    {
        $this->everpro = 'ok';
        $lead = $this->buyer();
        $this->ai = [$this->text('[AI] Halo kak, ada yang bisa dibantu?')];
        $this->says('Kak mau tanya');
        $this->assertSame('Halo kak, ada yang bisa dibantu?', last($this->sent()), 'The mark never reaches the buyer.');

        $this->csWrites($lead, 'Kak, untuk 2 tas jadi total Rp350.000 ya, sudah termasuk ongkir. Transfer ya kak', true);
        $facts = $this->in(fn () => AdminFacts::current($lead->fresh()));
        $this->assertSame(350000, $facts['total']);
        $this->assertSame('transfer', $facts['pembayaran']);
        $this->assertTrue($facts['activity']->meta['from_phone']);

        CarbonImmutable::setTestNow(now()->addMinutes(30));
        $this->ai = [$this->text('Bisa kak, dikirim besok.')];
        $this->says('Bisa dikirim besok kak?');
        $prompt = $this->lastPrompt();
        $this->assertStringContainsString('[AI] Halo kak, ada yang bisa dibantu?', $prompt);
        $this->assertStringContainsString('[Admin] Kak, untuk 2 tas jadi total Rp350.000', $prompt);
        $this->assertStringContainsString('PENANDA PENGIRIM', $prompt);

        $yes = $this->says('ok kak lanjut');
        $this->assertSame(AdminFacts::AGREED_REPLY, last($this->sent()));
        $this->assertSame(350000, $this->activities($lead, AdminFacts::AGREED)[0]->meta['total']);
        $this->assertSame(AiDraft::SENT, $this->draftFor($yes)->status);

        // An admin message without amounts is no order details: the AI answers as usual after the pause.
        $other = $this->buyer('6289900005679', 'Agnes Bria');
        $this->csWrites($other, 'Siap kak, ditunggu ya');
        CarbonImmutable::setTestNow(now()->addMinutes(30));
        $this->assertNull($this->in(fn () => AdminFacts::current($other->fresh())));
        $this->says('Bahannya apa kak?', '6289900005679');
        $this->assertSame('Baik, Kak.', last($this->sent()));
    }

    public function test_the_newest_admin_details_win(): void
    {
        $lead = $this->buyer();
        $this->csWrites($lead, self::DETAILS);
        CarbonImmutable::setTestNow(now()->addMinutes(3));
        $this->csWrites($lead, "Maaf kak koreksi:\nOngkir Rp40.000\nTotal: Rp209.000");

        $facts = $this->in(fn () => AdminFacts::current($lead->fresh()));
        $this->assertSame(['total' => 209000, 'ongkir' => 40000], ['total' => $facts['total'], 'ongkir' => $facts['ongkir']]);

        CarbonImmutable::setTestNow(now()->addMinutes(30));
        $this->ai = [$this->text('Totalnya Rp213.000 kak.'), $this->text('Totalnya Rp209.000 kak.')];
        $this->says('Totalnya jadi berapa kak?');
        $this->assertSame('Totalnya Rp209.000 kak.', last($this->sent()), 'The corrected total, never the older one.');

        $this->says('Iya sesuai');
        $this->assertSame(209000, $this->activities($lead, AdminFacts::AGREED)[0]->meta['total']);
    }

    public function test_a_new_order_or_a_recorded_one_ends_the_details_but_time_does_not(): void
    {
        $lead = $this->buyer();
        $this->csWrites($lead, self::DETAILS);

        // Three days later the details still hold, and the AI answers from them.
        CarbonImmutable::setTestNow(now()->addDays(3));
        $this->ai = [$this->text('Siap kak, pesanan Rp213.000 kami proses ya.')];
        $later = $this->says('Kak jadi ya, kapan dikirim?');
        $this->assertSame(AiDraft::SENT, $this->draftFor($later)->status, (string) $this->draftFor($later)->reason);
        $this->assertStringContainsString('Total: Rp213.000', $this->lastPrompt());
        $this->assertNotContains(ShopTools::CHECK, $this->lastTools());
        $this->assertNotNull($this->in(fn () => AdminFacts::current($lead->fresh())));

        // The form's order message starts a new order.
        $form = 'Halo admin, saya Yosef mau order Tas Badminton warna Merah 1 pcs';
        $this->assertNull($this->in(fn () => AdminFacts::current($lead->fresh(), $form)));

        // So does a new draft order; and a recorded order ends them too.
        $this->in(fn () => $lead->activities()->create(['type' => 'order_draft', 'body' => 'Pesanan baru (draft)']));
        $this->assertNull($this->in(fn () => AdminFacts::current($lead->fresh())));

        $second = $this->buyer('6289900005679', 'Agnes Bria');
        $this->csWrites($second, self::DETAILS);
        CarbonImmutable::setTestNow(now()->addMinute());
        $this->in(fn () => $second->activities()->create(['type' => 'order_recorded', 'body' => 'Pesanan tercatat']));
        $this->assertNull($this->in(fn () => AdminFacts::current($second->fresh())));

        // A parcel or the shipping stage after the details: ClosedOrder takes over.
        $third = $this->buyer('6289900005670', 'Maria Bria');
        $this->csWrites($third, self::DETAILS);
        CarbonImmutable::setTestNow(now()->addMinutes(5));
        $this->in(fn () => $third->fresh()->forceFill(['stage_id' => (new RetailStages)->stage(RetailStages::SHIPPING)->id, 'stage_entered_at' => now()])->save());
        $this->assertNull($this->in(fn () => AdminFacts::current($third->fresh())));
    }

    public function test_an_admins_promise_to_check_is_not_made_up(): void
    {
        $this->everpro = 'ok';
        $lead = $this->buyer();
        $this->csWrites($lead, 'Warna merah kami cek dulu stoknya ya kak');
        CarbonImmutable::setTestNow(now()->addMinutes(20));

        $this->says('Gimana kak, ada merahnya?');
        $this->assertStringContainsString('JANJI ADMIN YANG BELUM DIJAWAB', $this->lastPrompt());
        $this->assertStringContainsString('Warna merah kami cek dulu stoknya', $this->lastPrompt());

        // Answered by the admin since: no longer a promise.
        $this->csWrites($lead, 'Merah ready kak');
        $this->assertNull($this->in(fn () => AdminFacts::promise($lead->fresh())));
    }

    public function test_the_inbox_shows_the_admins_details_and_can_cancel_them(): void
    {
        $lead = $this->buyer();
        $this->csWrites($lead, self::DETAILS);
        CarbonImmutable::setTestNow(now()->addMinutes(30));
        $this->says('Iyah sudah sesuai');
        $this->actingInTenant($this->adminOf($this->shop), $this->shop);

        $page = Livewire::test(Inbox::class)->call('open', $lead->id)->assertSee('AI memakai rincian dari admin')->assertSee('total Rp213.000')
            ->assertSee('Pembeli setuju')->assertSee('Batalkan')->assertDontSee('Serahkan kembali ke AI');
        $page->call('cancelAdminFacts')->assertNotified('Rincian dari admin tidak dipakai AI lagi');
        $this->assertNull($this->in(fn () => AdminFacts::current($lead->fresh())));

        // The AI prices again as before (the shop's tools are back); a newer admin message with details is used again.
        $this->everpro = 'ok';
        $this->says('Kak bahannya apa ya?');
        $this->assertContains(ShopTools::CHECK, $this->lastTools());
        CarbonImmutable::setTestNow(now()->addMinutes(1));
        $this->csWrites($lead, 'Ongkir Rp44.000, total Rp213.000 ya kak');
        $this->assertSame(213000, $this->in(fn () => AdminFacts::current($lead->fresh()))['total']);
    }

    public function test_the_cs_hold_setting_is_gone(): void
    {
        $this->assertArrayNotHasKey('cs_hold_hours', AiSettings::fromForm(['cs_hold_hours' => 3]));
        $this->assertArrayNotHasKey('cs_hold_hours', AiSettings::of(null)->form());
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
    }

    public function test_details_are_read_only_when_clear(): void
    {
        $this->assertSame(['total' => 213000, 'ongkir' => 44000, 'diskon' => null], array_intersect_key(CsDetails::read("Ongkir Rp44.000\nTotal: Rp 213.000"), array_flip(['total', 'ongkir', 'diskon'])));
        $this->assertSame(213000, CsDetails::total('TOTAL : Rp. 213.000,-'));
        $this->assertSame(213000, CsDetails::total('total bayar 213rb ya kak'));
        $this->assertNull(CsDetails::total('Total 2 pcs ya kak'), 'A count is not money.');
        $this->assertNull(CsDetails::total('Total Rp200.000 atau total Rp213.000'), 'Two totals: not clear.');
        $this->assertNull(CsDetails::read('Ongkir JNE ke alamat kakak sedang dicek, nanti totalnya kami kabari, ada 3 pilihan Rp20.000')['ongkir']);

        $read = CsDetails::read("Produk: Tas Badminton\nWarna: Hitam\nOngkir 20rb\nTotal Rp219.000\nPembayaran COD");
        $this->assertSame(['Tas Badminton', 'Hitam', 'cod'], [$read['produk'], $read['varian'], $read['pembayaran']]);
        $this->assertNull(CsDetails::payment('Bisa COD atau transfer kak'), 'Both: not clear.');
        $this->assertFalse(AdminFacts::details('Siap kak, ditunggu ya'));

        $this->assertTrue(AdminFacts::agrees('Iyah sudah sesuai'));
        $this->assertTrue(AdminFacts::agrees('iya kak sesuai'));
        $this->assertFalse(AdminFacts::agrees('Kak kapan dikirim ya'));

        $this->assertTrue(AdminFacts::saysChecking('Baik kak, ongkir ke alamat kakak sedang kami cek dulu ya'));
        $this->assertFalse(AdminFacts::saysChecking('Ongkirnya Rp44.000 kak.'));
        $this->assertSame("Baik kak\nSiap", ConversationHistory::unmark("[AI] Baik kak\n[Admin]: Siap"));
    }
}
