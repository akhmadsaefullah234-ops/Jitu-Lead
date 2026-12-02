<?php

namespace Tests\Feature;

use App\Actions\GenerateAiReply;
use App\Actions\HandleInboundWhatsApp;
use App\Actions\ProvisionTenant;
use App\Ai\AiSettings;
use App\Ai\PaymentProofReply;
use App\Ai\ShopTools;
use App\Automation\RetailStages;
use App\Enums\AiMode;
use App\Enums\MessageStatus;
use App\Enums\WaChannelStatus;
use App\Enums\WaChannelType;
use App\Mail\PaymentProofReceived;
use App\Models\AiDraft;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaChannel;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Support\CurrentTenant;
use App\Support\PhoneNumber;
use App\WhatsApp\GatewayUrlGuard;
use App\WhatsApp\InboundMessage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Prompt AO part 2 (2-12-2026, leads #1280 and #1291): a transfer proof from a shop's buyer is flagged for every
 * unpaid transfer lead that was told how to pay (instruction or the admin's details), and answered once by the
 * system's fixed reply, never by the model, never "lunas", "diterima" or an amount. Only an admin confirms payment.
 */
class TransferProofReplyTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $shop;

    private WaChannel $channel;

    /** @var list<array> */
    private array $ai = [];

    private int $aiCalls = 0;

    private int $n = 0;

    private const BUYER = '6289900001280';

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Jakarta'));
        $this->shop = app(ProvisionTenant::class)('Quicker Sport', 'quicker-sport', User::factory()->create(), 'retail');
        $this->in(fn () => Property::create(['name' => 'Tas Badminton', 'price_from' => 199000, 'weight_grams' => 300]));

        config(['services.anthropic.key' => 'test-key', 'whatsapp.allow_private_gateway_hosts' => false]);
        GatewayUrlGuard::resolveUsing(fn (string $host) => $host === 'gw.example.com' ? ['93.184.216.34'] : []);
        Http::fake([
            'api.anthropic.com/*' => function () {
                $this->aiCalls++;

                return Http::response(array_shift($this->ai) ?? $this->text('Baik, Kak.'));
            },
            'gw.example.com/*' => fn () => Http::response(['id' => 'g'.++$this->n]),
        ]);
        Mail::fake();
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

    private function text(string $text): array
    {
        return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    private function receive(string $type, ?string $body = null, array $media = [], string $phone = self::BUYER): WaMessage
    {
        return $this->in(fn () => app(HandleInboundWhatsApp::class)->message($this->channel, new InboundMessage(
            'in-'.++$this->n, PhoneNumber::normalize($phone), $type, $body, $media === [] ? null : $media, CarbonImmutable::now(), 'Ria',
        )));
    }

    /** A buyer in the given stage, paying by transfer unless said otherwise; the AI answers automatically. */
    private function buyer(string $stage, array $attributes = [], string $phone = self::BUYER): Lead
    {
        $this->mode(AiMode::Off);
        $this->receive('text', 'Halo kak', phone: $phone);

        return $this->in(function () use ($stage, $attributes, $phone) {
            $lead = Lead::query()->where('phone', PhoneNumber::normalize($phone))->firstOrFail();
            $lead->forceFill($attributes + ['payment_type' => 'transfer', 'stage_id' => (new RetailStages)->stage($stage)->id, 'stage_entered_at' => now()])->save();
            $this->channel->forceFill(['ai_mode' => AiMode::Auto])->save();

            return $lead->fresh('stage');
        });
    }

    private function mode(AiMode $mode): void
    {
        $this->in(fn () => $this->channel->forceFill(['ai_mode' => $mode])->save());
    }

    /** CS writes the order's details by hand; the usual agent pause starts unless $pause is false. */
    private function csWrites(Lead $lead, string $text, bool $pause = true): void
    {
        $this->in(function () use ($lead, $text, $pause) {
            $conversation = WaConversation::query()->where('lead_id', $lead->id)->firstOrFail();
            $conversation->messages()->create(['channel_id' => $this->channel->id, 'direction' => 'out', 'type' => 'text', 'body' => $text,
                'status' => MessageStatus::Sent, 'sent_at' => now(), 'origin' => 'agent']);
            $pause ? $conversation->pauseAiFor(AiSettings::of($this->shop->fresh())->agentPauseSeconds()) : null;
        });
    }

    /** @return list<string> what the system or the AI sent the buyer, oldest first */
    private function replies(): array
    {
        return $this->in(fn () => WaMessage::query()->where('direction', 'out')->where(fn ($q) => $q->whereNull('origin')->orWhere('origin', '!=', 'agent'))
            ->orderBy('id')->pluck('body')->all());
    }

    private function proofs(Lead $lead): int
    {
        return $this->in(fn () => LeadActivity::query()->where('lead_id', $lead->id)->where('type', 'payment_proof')->where('body', 'Bukti transfer masuk, perlu dicek')->count());
    }

    private function flagged(Lead $lead): bool
    {
        return $this->in(fn () => $lead->fresh()->payment_proof_at) !== null;
    }

    private const DETAILS = "Baik kak, rinciannya:\nTas Badminton Hitam x1 Rp199.000\nOngkir JNE Rp15.000\nTotal: Rp214.000, transfer ke BCA 123 a.n. Quicker";

    public function test_1280_a_picture_then_text_while_waiting_for_payment_gets_one_fixed_reply(): void
    {
        $lead = $this->buyer(RetailStages::PAYMENT, ['payment_instruction_sent_at' => now()->subDay()]);
        $before = count($this->replies());

        $this->receive('image');
        CarbonImmutable::setTestNow(now()->addSeconds(4));
        $this->receive('text', 'lupa ngirim semalam');

        $this->assertTrue($this->flagged($lead));
        $this->assertSame(1, $this->proofs($lead));
        Mail::assertSent(PaymentProofReceived::class);
        $this->assertSame([PaymentProofReply::DEFAULT], array_slice($this->replies(), $before), 'One reply for the picture and its text.');
        $this->assertSame(0, $this->aiCalls, 'Never the model.');
        $this->assertNull($this->in(fn () => $lead->fresh()->paid_at), 'Never taken as paid.');
        $this->assertSame(RetailStages::PAYMENT, $this->in(fn () => (new RetailStages)->keyOf($lead->fresh()->stage)));

        // A second proof later: flagged again, answered once more.
        CarbonImmutable::setTestNow(now()->addMinutes(30));
        $this->receive('image');
        $this->assertSame(2, $this->proofs($lead));
        $this->assertSame([PaymentProofReply::DEFAULT, PaymentProofReply::DEFAULT], array_slice($this->replies(), $before));
    }

    public function test_1291_a_proof_at_order_masuk_after_the_admins_details_is_flagged_and_cs_replying_gets_no_system_reply(): void
    {
        $lead = $this->buyer(RetailStages::ORDER);
        $this->csWrites($lead, self::DETAILS);
        $before = count($this->replies());

        $this->receive('image');

        $this->assertTrue($this->flagged($lead));
        $this->assertSame(1, $this->proofs($lead));
        Mail::assertSent(PaymentProofReceived::class);
        $this->assertSame([], array_slice($this->replies(), $before), 'CS is replying: no system reply.');
        $this->assertSame(0, $this->aiCalls);

        // Without the pause the same proof at Order masuk gets the fixed reply.
        $other = $this->buyer(RetailStages::ORDER, phone: '6289900001291');
        $this->csWrites($other, self::DETAILS, pause: false);
        $this->receive('image', phone: '6289900001291');
        $this->assertTrue($this->flagged($other));
        $this->assertSame([PaymentProofReply::DEFAULT], array_slice($this->replies(), $before));
    }

    public function test_a_pdf_after_the_payment_instruction_is_a_proof(): void
    {
        $lead = $this->buyer(RetailStages::ORDER, ['payment_instruction_sent_at' => now()->subHour()]);

        $this->receive('document', null, ['mime_type' => 'application/pdf', 'filename' => 'bukti-bca.pdf']);

        $this->assertTrue($this->flagged($lead));
        $this->assertSame(PaymentProofReply::DEFAULT, last($this->replies()));
    }

    public function test_no_instruction_cod_or_already_paid_is_not_flagged_and_gets_no_reply(): void
    {
        // Transfer at Order masuk, but nobody told the buyer how to pay yet.
        $plain = $this->buyer(RetailStages::ORDER);
        $before = count($this->replies());
        $this->receive('image');
        $this->assertFalse($this->flagged($plain));

        // COD, even with the admin's details.
        $cod = $this->buyer(RetailStages::ORDER, ['payment_type' => 'cod'], '6289900002001');
        $this->csWrites($cod, self::DETAILS, pause: false);
        $this->receive('image', phone: '6289900002001');
        $this->assertFalse($this->flagged($cod));

        // Paid already.
        $paid = $this->buyer(RetailStages::PAYMENT, ['paid_at' => now()], '6289900002002');
        $this->receive('image', phone: '6289900002002');
        $this->assertFalse($this->flagged($paid));

        $this->assertSame([], array_slice($this->replies(), $before));
        $this->assertSame(0, $this->aiCalls, 'A picture alone never starts the model.');
        Mail::assertNothingSent();
    }

    public function test_the_guard_uses_the_proof_reply_and_never_asks_the_way_of_paying_again(): void
    {
        // The proof came in while the AI was off; later the buyer writes and the model calls it paid.
        $lead = $this->buyer(RetailStages::PAYMENT);
        $this->mode(AiMode::Off);
        $this->receive('image');
        $this->assertTrue($this->flagged($lead));
        $this->mode(AiMode::Auto);

        CarbonImmutable::setTestNow(now()->addMinutes(10));
        $this->ai = [$this->text('Pembayaran Kakak sudah kami terima, pesanan segera dikirim ya.')];
        $message = $this->receive('text', 'sudah ya kak');

        $this->assertSame(PaymentProofReply::DEFAULT, last($this->replies()));
        $this->assertStringContainsString('bukti transfer masuk', (string) $this->in(fn () => AiDraft::query()->where('message_id', $message->id)->value('reason')));

        // No proof, way of paying known (#1280's old reply): the safe reply does not ask COD or transfer again.
        $other = $this->buyer(RetailStages::PAYMENT, phone: '6289900003001');
        $this->ai = [$this->text('Transfer sudah masuk ya Kak.'), $this->text('Dana sudah kami terima ya Kak.')];
        $this->receive('text', 'sudah transfer kak', phone: '6289900003001');

        $this->assertSame(GenerateAiReply::SAFE_PAYMENT_KNOWN_REPLY, last($this->replies()));
        $this->assertStringNotContainsString('COD atau transfer', (string) last($this->replies()));
        $this->assertFalse($this->flagged($other));
    }

    public function test_the_reply_never_says_paid_received_or_an_amount_and_its_text_can_be_set_in_arahan_ai(): void
    {
        $this->assertTrue(PaymentProofReply::safe(PaymentProofReply::DEFAULT));
        $this->assertDoesNotMatchRegularExpression('/\blunas\b|\bditerima\b|\d/iu', PaymentProofReply::DEFAULT);
        $this->assertTrue(ShopTools::claimsPaymentReceived('Pembayaran sudah kami terima'), 'The guard itself is unchanged.');

        foreach (['Pembayaran sudah lunas ya kak', 'Transfer Rp214.000 sudah diterima', 'Dana sudah masuk kak'] as $bad) {
            $this->assertFalse(PaymentProofReply::safe($bad), $bad);
            $this->assertNull(AiSettings::fromForm(['proof_message' => $bad])['proof_message'], $bad);
        }

        $own = 'Makasih kak, buktinya kami teruskan ke admin untuk dicek dulu ya 🙏';
        $this->shop->forceFill(['ai_settings' => AiSettings::fromForm(['proof_message' => $own])])->save();
        $this->assertSame($own, PaymentProofReply::text($this->shop->fresh()));

        $lead = $this->buyer(RetailStages::PAYMENT);
        $this->receive('image');
        $this->assertTrue($this->flagged($lead));
        $this->assertSame($own, last($this->replies()));
    }
}
