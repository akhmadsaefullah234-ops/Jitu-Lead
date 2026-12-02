<?php

namespace Tests\Feature;

use App\Actions\GenerateAiReply;
use App\Actions\HandleInboundWhatsApp;
use App\Actions\MoveLeadToStage;
use App\Actions\ProvisionTenant;
use App\Ai\AdminAmounts;
use App\Ai\AiSettings;
use App\Ai\ReplySignals;
use App\Ai\ShopTools;
use App\Automation\RetailStages;
use App\Enums\AiMode;
use App\Enums\MessageStatus;
use App\Enums\WaChannelStatus;
use App\Enums\WaChannelType;
use App\Jobs\GenerateAiReplyJob;
use App\Models\AiDraft;
use App\Models\CarrierAccount;
use App\Models\ConversionEvent;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\TrackingSetting;
use App\Models\User;
use App\Models\WaChannel;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Shipping\Shipments\AutoShipments;
use App\Shipping\Shipments\ProviderLocations;
use App\Shipping\Shipments\Shipments;
use App\Support\CurrentTenant;
use App\Support\PhoneNumber;
use App\WhatsApp\GatewayUrlGuard;
use App\WhatsApp\InboundMessage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Prompt AE (30-11-2026, lead #1251): the flow from before #154 stays, with one fix. When an admin already wrote the
 * shipping cost or total by hand (Inbox or phone) after the order started, and the order is not recorded or linked,
 * the AI never says "ongkir sedang dicek" again (App\Ai\AdminAmounts): a plain yes gets one "pesanannya kami proses",
 * other messages are answered as usual but never with another shipping cost or total. Chats without such a message
 * are unchanged.
 *
 * Prompt AF (30-11-2026): the buyer's acceptance records the order with the admin's total and shipping, like any
 * closing (one Purchase, resi otomatis collecting the admin total, or CS told to make the resi by hand).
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

        if ($this->everpro === 'ready' && $path === '/shipment/v2/rates') {
            return Http::response(['data' => ['regular' => [[
                'signed_key' => 'sig-jne-reg', 'name' => 'Everpro', 'logistic_name' => 'JNE', 'logistic_logo_url' => 'https://cdn.example.com/jne.png',
                'rate_code' => 'REG23', 'rate_name' => 'Regular', 'min_duration' => 2, 'max_duration' => 3, 'duration_type' => 'DAY',
                'price' => 44000, 'shipment_price_after_discount' => 44000, 'surcharge' => 0, 'insurance_price' => 0, 'weight' => 1, 'volume_weight' => 0,
                'is_available_pickup_today' => true, 'cashback' => 0, 'is_flat_rate' => false, 'is_use_wood_packing' => false, 'logistic_code' => '',
            ]], 'express' => [], 'same_day' => [], 'instant' => [], 'cargo' => [], 'vehicle' => []]]);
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

    /** What CS was told (the bell in the app), newest last. */
    private function notices(): array
    {
        return DatabaseNotification::query()->orderBy('created_at')->get()->map(fn ($n) => ($n->data['title'] ?? '').' | '.($n->data['body'] ?? ''))->all();
    }

    private function orders(Lead $lead): array
    {
        return $this->activities($lead, 'order_recorded');
    }

    private function purchases(Lead $lead): int
    {
        return $this->in(fn () => ConversionEvent::query()->where('lead_id', $lead->id)->where('event_name', 'Purchase')->count());
    }

    /** Resi otomatis on (Pengaturan > Pengiriman), with the shop's sender data. */
    private function autoResi(): void
    {
        $this->in(fn () => CarrierAccount::query()->firstOrFail()->forceFill(['settings' => [
            'origin_id' => 'SD-ORIGIN', 'origin_postal' => '17540', 'service' => 'JNE REG', 'shipment_type' => 'PICKUP',
            'sender_name' => 'Quicker Sport', 'sender_phone' => '081100000002', 'sender_address' => 'Jl. Raya Bekasi 1', 'auto' => ['enabled' => true],
        ]])->save());
    }

    /** Meta's Purchase on "Dikemas & dikirim", as a shop that tracks its ads. */
    private function tracking(): void
    {
        $this->in(fn () => TrackingSetting::create([
            'meta_pixel_id' => '1234567890', 'credentials' => ['meta_capi_token' => 'meta-secret'],
            'pipeline_events' => ['enabled' => true, 'hot' => '', 'stages' => [(new RetailStages)->stage(RetailStages::SHIPPING)->id => 'Purchase']],
        ]));
    }

    private function stageKey(Lead $lead): ?string
    {
        return $this->in(fn () => (new RetailStages)->keyOf($lead->fresh()->stage));
    }

    public function test_1251_destination_not_found_the_yes_records_the_order_counts_the_closing_and_tells_cs_to_make_the_resi(): void
    {
        $this->autoResi();
        $this->tracking();
        $lead = $this->buyer();
        // Everpro has no place for this address: no resi otomatis.
        $this->in(fn () => $lead->forceFill(['provider_location_state' => ProviderLocations::NONE, 'provider_location_id' => null, 'provider_location_candidates' => []])->save());

        // 11:06 the buyer asks; Everpro cannot price NTT: "sedang dicek", handed to CS (as before #154).
        CarbonImmutable::setTestNow(now()->addMinutes(6));
        $this->says('Ongkir ke alamat saya berapa kak? COD');
        $this->assertSame(1, $this->checkReplies());

        // 11:12 the admin writes the details by hand in the Inbox.
        CarbonImmutable::setTestNow(now()->addMinutes(6));
        $this->csWrites($lead, self::DETAILS);
        $calls = $this->aiCalls;

        // 11:44 "Iyah sudah sesuai": recorded with the admin's numbers, no model, no second check, no COD check.
        CarbonImmutable::setTestNow(now()->addMinutes(32));
        $before = count($this->sent());
        $yes = $this->says('Iyah sudah sesuai');

        $reply = array_slice($this->sent(), $before);
        $this->assertCount(1, $reply);
        $this->assertStringContainsString('pesanannya sudah kami catat', $reply[0]);
        $this->assertStringContainsString('Rp 213.000', $reply[0]);
        $this->assertStringContainsString('COD', $reply[0]);
        $this->assertSame(1, $this->checkReplies());
        $this->assertSame($calls, $this->aiCalls, 'The model is not needed for it.');
        $this->assertSame(AiDraft::SENT, $this->draftFor($yes)->status);

        $orders = $this->orders($lead);
        $this->assertCount(1, $orders);
        $this->assertTrue($orders[0]->meta['rincian_admin']);
        $this->assertSame(213000, $orders[0]->meta['total'], 'The admin total, not priced again.');
        $this->assertSame(14000, $orders[0]->meta['ongkir'], 'Ongkir 44.000 less the shipping discount 30.000.');
        $this->assertStringContainsString('rincian admin', $orders[0]->body);

        $fresh = $this->in(fn () => $lead->fresh());
        $this->assertSame(213000, (int) $fresh->deal_value);
        $this->assertSame(14000, (int) $fresh->shipping_cost);
        $this->assertSame('cod', $fresh->payment_type);
        $this->assertNull($fresh->payment_type_source, 'Confirmed by the buyer: Buat resi does not ask again.');
        $this->assertSame(RetailStages::SHIPPING, $this->stageKey($lead), 'Closing, as any COD order.');
        $this->assertSame(1, $this->purchases($lead));
        $this->assertSame([], $this->activities($lead, 'order_check_sent'), 'No second COD confirmation.');

        // No resi otomatis for an address Everpro cannot find: the lead waits for a resi by hand and CS is told why.
        $this->assertSame(AutoShipments::SKIPPED, $fresh->auto_shipment_state);
        $notices = implode("\n", $this->notices());
        $this->assertStringContainsString('Pesanan perlu resi manual', $notices);
        $this->assertStringContainsString('lokasi tujuan tidak ketemu', $notices);
        $this->assertTrue($this->in(fn () => Lead::query()->whereKey($lead->id)->tap(fn ($q) => AutoShipments::scopeReady($q, false))->exists()), 'In the list of resi still to make.');

        // A second yes records nothing and sends no second Purchase.
        $this->ai = [$this->silent()];
        $this->says('ok kak ditunggu');
        $this->assertCount(1, $this->orders($lead));
        $this->assertSame(1, $this->purchases($lead));
    }

    public function test_destination_found_the_resi_otomatis_collects_the_admins_total(): void
    {
        $this->autoResi();
        $this->everpro = 'ready';
        $lead = $this->buyer();
        $this->in(fn () => $lead->forceFill(['shipping_address_parts' => $lead->shipping_address_parts + ['street' => 'Jl. Ahmad Yani', 'house' => '7', 'rt_rw' => '001/002']])->save());
        $this->csWrites($lead, self::DETAILS);

        CarbonImmutable::setTestNow(now()->addMinutes(20));
        $this->says('iya kak sesuai');

        $fresh = $this->in(fn () => $lead->fresh());
        $this->assertSame(AutoShipments::SCHEDULED, $fresh->auto_shipment_state, (string) $fresh->auto_shipment_note);
        $this->assertSame([], array_filter($this->notices(), fn ($n) => str_contains($n, 'resi manual')));

        $draft = $this->in(fn () => app(Shipments::class)->draft($fresh));
        $this->assertSame([], $draft->problems);
        $this->assertTrue($draft->cod);
        $this->assertSame(14000, $draft->charged, 'The shipping the buyer agreed to.');
        $this->assertSame(213000 + $draft->rate->codFee, $draft->codAmount, 'COD = the admin total (plus the provider fee, as usual).');
    }

    public function test_transfer_follows_the_transfer_flow_with_the_admins_total(): void
    {
        $lead = $this->buyer();
        $this->csWrites($lead, "Rinciannya kak:\nTas Badminton Hitam x1 Rp199.000\nOngkir Rp14.000\nTotal Rp213.000, pembayaran via transfer ya");

        CarbonImmutable::setTestNow(now()->addMinutes(10));
        $this->says('Oke kak');

        $this->assertStringContainsString('Rp 213.000', last($this->sent()));
        $this->assertStringContainsString('transfer', last($this->sent()));
        $fresh = $this->in(fn () => $lead->fresh());
        $this->assertSame('transfer', $fresh->payment_type);
        $this->assertSame(213000, (int) $fresh->deal_value);
        $this->assertNull($fresh->paid_at, 'Never taken as paid.');
        $this->assertSame(RetailStages::PAYMENT, $this->stageKey($lead));
        $this->assertCount(1, $this->orders($lead));
    }

    public function test_an_unknown_way_of_paying_is_the_only_question_then_the_order_is_recorded(): void
    {
        $lead = $this->buyer();
        $this->csWrites($lead, "Tas Badminton Hitam x1 Rp199.000\nOngkir Rp14.000\nTotal Rp213.000");
        CarbonImmutable::setTestNow(now()->addMinutes(10));
        $calls = $this->aiCalls;

        $this->says('iya sudah sesuai kak');
        $this->assertSame(AdminAmounts::PAYMENT_QUESTION, last($this->sent()));
        $this->assertSame([], $this->orders($lead));

        $this->says('COD kak');
        $this->assertStringContainsString('COD', last($this->sent()));
        $this->assertSame($calls, $this->aiCalls);
        $this->assertCount(1, $this->orders($lead));
        $this->assertSame('cod', $this->in(fn () => $lead->fresh()->payment_type));
        $this->assertSame(RetailStages::SHIPPING, $this->stageKey($lead));
    }

    public function test_the_admins_product_line_wins_over_the_lead(): void
    {
        $lead = $this->buyer();
        $this->in(fn () => Property::create(['name' => 'Raket Pro', 'price_from' => 150000, 'weight_grams' => 200]));
        $this->csWrites($lead, "Rincian:\nRaket Pro Merah x2\nOngkir Rp20.000\nTotal Rp320.000 COD");
        CarbonImmutable::setTestNow(now()->addMinutes(10));

        $this->says('siap kak');

        $fresh = $this->in(fn () => $lead->fresh());
        $this->assertSame('Merah', $fresh->variant);
        $this->assertSame(2, (int) $fresh->quantity);
        $this->assertSame('Raket Pro', $this->in(fn () => $fresh->property->name));
        $this->assertSame(320000, (int) $fresh->deal_value);
    }

    public function test_a_change_to_the_order_goes_to_cs_and_nothing_is_recorded(): void
    {
        $lead = $this->buyer();
        $this->csWrites($lead, self::DETAILS);
        CarbonImmutable::setTestNow(now()->addMinutes(10));

        $this->ai = [['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'tu_x', 'name' => ReplySignals::HANDOFF_TOOL, 'input' => ['alasan' => 'pembeli mengubah warna']]]]];
        $change = $this->says('iya tapi warnanya merah ya kak');

        $this->assertSame(AiDraft::HANDOFF, $this->draftFor($change)->status);
        $this->assertSame([], $this->orders($lead));

        // The model never tells the buyer the order is processed when nothing was recorded.
        $this->ai = [$this->text('Siap kak, pesanannya kami proses ya.')];
        $other = $this->says('oke kak, ditunggu kabarnya ya');
        $this->assertSame(AiDraft::HANDOFF, $this->draftFor($other)->status);
        $this->assertSame([], $this->orders($lead));
    }

    public function test_totals_that_disagree_go_to_cs_who_is_told(): void
    {
        $lead = $this->buyer();
        $this->csWrites($lead, "Ongkir Rp14.000\nTotal Rp213.000\nTotal bayar Rp243.000 (COD)");
        CarbonImmutable::setTestNow(now()->addMinutes(10));

        $yes = $this->says('iya kak');

        $this->assertSame(AdminAmounts::AGREED_REPLY, last($this->sent()));
        $this->assertStringContainsString(AdminAmounts::CONFLICT_REASON, $this->draftFor($yes)->reason);
        $this->assertSame([], $this->orders($lead));
        $this->assertStringContainsString('Pesanan perlu dicek CS', implode("\n", $this->notices()));
    }

    public function test_an_order_the_admin_closed_by_hand_is_not_recorded_again(): void
    {
        $this->tracking();
        $lead = $this->buyer();
        $this->csWrites($lead, self::DETAILS);

        // CS records it and moves it to Dikemas & dikirim (one Purchase).
        CarbonImmutable::setTestNow(now()->addMinute());
        $this->in(function () use ($lead) {
            $lead->activities()->create(['type' => 'order_recorded', 'body' => 'Pesanan dicatat oleh CS']);
            app(MoveLeadToStage::class)($lead->fresh(), (new RetailStages)->stage(RetailStages::SHIPPING), $this->shop->activeUsers()->first());
        });
        $this->assertSame(1, $this->purchases($lead));

        CarbonImmutable::setTestNow(now()->addMinutes(10));
        $this->ai = [$this->silent()];
        $this->says('iya kak sesuai');

        $this->assertCount(1, $this->orders($lead));
        $this->assertSame(1, $this->purchases($lead));
    }

    public function test_a_yes_within_the_agents_pause_is_recorded_once_the_pause_ends(): void
    {
        $lead = $this->buyer();
        config(['queue.default' => 'database']);
        Queue::fake();
        $this->csWrites($lead, self::DETAILS);

        // One minute after the admin's message: the AI keeps out for now (the agent's pause), nothing is lost.
        CarbonImmutable::setTestNow(now()->addMinute());
        $yes = $this->says('iya sesuai kak');
        $this->runReplyJobs();
        $this->assertNull($this->draftFor($yes));
        $this->assertSame([], $this->orders($lead));
        Queue::assertPushed(GenerateAiReplyJob::class, fn (GenerateAiReplyJob $job) => $job->messageId === $yes->id && $job->delay !== null);

        CarbonImmutable::setTestNow(now()->addMinutes(5));
        $this->runReplyJobs();
        $this->assertSame(AiDraft::SENT, $this->draftFor($yes)->status);
        $this->assertCount(1, $this->orders($lead));
    }

    /** Runs the reply jobs the fake queue holds and has not run yet. */
    private function runReplyJobs(): void
    {
        foreach (Queue::pushed(GenerateAiReplyJob::class) as $job) {
            if (! in_array(spl_object_id($job), $this->ran, true)) {
                $this->ran[] = spl_object_id($job);
                app()->call([$job, 'handle']);
            }
        }
    }

    /** @var list<int> */
    private array $ran = [];

    public function test_1251_three_days_later_the_admins_amounts_still_hold(): void
    {
        $lead = $this->buyer();
        $this->says('Ongkir ke alamat saya berapa kak? COD');
        $this->csWrites($lead, self::DETAILS, true);

        CarbonImmutable::setTestNow(now()->addDays(3));
        $this->ai = [$this->text('Bahannya polyester tebal kak, totalnya tetap Rp213.000 ya.')];
        $this->says('Kak bahannya apa? totalnya berapa?');
        $this->assertSame('Bahannya polyester tebal kak, totalnya tetap Rp213.000 ya.', last($this->sent()));
        $this->assertStringContainsString('RINCIAN DARI ADMIN', $this->lastPrompt());
        $this->assertNotContains(ShopTools::CHECK, $this->lastTools(), 'Nothing is priced again.');

        $this->says('iya sudah sesuai kak');
        $this->assertStringContainsString('Rp 213.000', last($this->sent()));
        $this->assertCount(1, $this->orders($lead));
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

    /** Prompt AO, lead #1283: "yang lainnya sudah sesuai" is a yes to the admin's details; a change in the same reply is not. */
    public function test_1283_other_words_for_yes_record_the_order_and_a_change_goes_to_cs(): void
    {
        foreach (['yang lainnya sudah sesuai', 'Yang lainnya sudah sesuai kak', 'sudah sesuai', 'lainnya sudah benar', 'betul', 'benar kak', 'semuanya sudah benar 🙏', 'iya sudah betul semua'] as $yes) {
            $this->assertTrue(AdminAmounts::agrees($yes), $yes);
        }

        foreach (['dusun dihilangkan saja, yang lainnya sudah sesuai', 'yang lainnya', 'alamatnya salah, yang lainnya sudah benar', 'yang lainnya sudah sesuai, tapi warnanya merah'] as $no) {
            $this->assertFalse(AdminAmounts::agrees($no), $no);
        }

        $lead = $this->buyer();
        $this->csWrites($lead, self::DETAILS);

        CarbonImmutable::setTestNow(now()->addMinutes(10));
        $before = count($this->sent());
        $this->says('yang lainnya sudah sesuai');

        $this->assertCount(1, array_slice($this->sent(), $before));
        $this->assertStringContainsString('Rp 213.000', last($this->sent()));
        $this->assertCount(1, $this->orders($lead));
        $this->assertSame(213000, (int) $this->in(fn () => $lead->fresh())->deal_value);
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
        $this->assertSame('cod', AdminAmounts::payment('iya COD kak'));
        $this->assertSame('transfer', AdminAmounts::payment('transfer aja kak'));
        $this->assertNull(AdminAmounts::payment('transfer ke rekening mana kak?'));
        $this->assertSame(['total' => 213000, 'ongkir' => 14000], AdminAmounts::figures([self::DETAILS], 199000));
        $this->assertSame(['total' => 350000, 'ongkir' => 0], AdminAmounts::figures(['Kak, untuk 2 tas jadi total Rp350.000 ya, sudah termasuk ongkir'], 398000), 'A total below the catalogue prices: shipping included.');
        $this->assertSame(['total' => 244000, 'ongkir' => 45000], AdminAmounts::figures(['ongkirnya 45rb kak'], 199000), 'No total written: the catalogue price plus the admin shipping.');
        $this->assertSame(['total' => 213000, 'ongkir' => 44000], AdminAmounts::figures(['Ongkirnya Rp44.000 kak, total Rp213.000'], 199000), 'Each amount to its own word.');
        $this->assertIsString(AdminAmounts::figures(["Total Rp213.000\nTotal Rp243.000"], 199000), 'Two totals: not certain.');
        $this->assertIsString(AdminAmounts::figures(['Baik kak ditunggu'], null));
        $this->assertTrue(AdminAmounts::claimsProcessed('Siap kak, pesanannya kami proses ya'));
        $this->assertFalse(AdminAmounts::claimsProcessed('Bahannya polyester kak'));
    }

    private function held(Lead $lead, string $text = ''): ?array
    {
        return $this->in(fn () => AdminAmounts::current($lead->fresh(), WaConversation::query()->where('lead_id', $lead->id)->firstOrFail(), $text));
    }
}
