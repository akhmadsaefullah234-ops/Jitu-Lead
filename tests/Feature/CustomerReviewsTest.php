<?php

namespace Tests\Feature;

use App\Actions\HandleInboundWhatsApp;
use App\Actions\ProvisionTenant;
use App\Enums\AiMode;
use App\Enums\Role;
use App\Enums\WaChannelStatus;
use App\Enums\WaChannelType;
use App\Filament\Pages\CustomerReviews;
use App\Filament\Pages\Inbox;
use App\Models\AiDraft;
use App\Models\CustomerReview;
use App\Models\Lead;
use App\Models\Property;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaChannel;
use App\Models\WaMessage;
use App\Reviews\ChatPicture;
use App\Reviews\ReviewSender;
use App\Reviews\ReviewSettings;
use App\Reviews\ReviewText;
use App\Shipping\Carriers\ShipmentStatus;
use App\Support\CurrentTenant;
use App\Support\PhoneNumber;
use App\WhatsApp\GatewayUrlGuard;
use App\WhatsApp\InboundMessage;
use App\WhatsApp\WhatsAppException;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Review Pelanggan (Prompt AG): off by default; candidates only from buyers whose parcel arrived and never from
 * complaints, proofs or addresses; names, numbers, addresses and resi hidden; nothing sent unless approved and
 * allowed by the buyer; the AI sends at most two, once per conversation, only with its own switch on, never to a
 * complaint; one agency never sees another's reviews.
 */
class CustomerReviewsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Property $kaos;

    private WaChannel $channel;

    /** @var list<array> */
    private array $ai = [];

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['services.anthropic.key' => 'test-key', 'whatsapp.allow_private_gateway_hosts' => false]);
        GatewayUrlGuard::resolveUsing(fn (string $host) => $host === 'gw.example.com' ? ['93.184.216.34'] : []);
        Http::fake([
            'api.anthropic.com/*' => fn () => Http::response(array_shift($this->ai) ?? $this->text('Baik, Kak.')),
            'gw.example.com/*' => fn () => Http::response(['id' => 'g'.++$this->n]),
        ]);

        $this->tenant = app(ProvisionTenant::class)('Quicker Sport', 'quicker-sport', User::factory()->create(), 'retail');
        $this->kaos = $this->in(fn () => Property::create(['name' => 'Kaos Lari', 'price_from' => 89000, 'weight_grams' => 300]));
        $this->channel = $this->in(fn () => WaChannel::create([
            'type' => WaChannelType::Gateway, 'name' => 'GW', 'phone' => '+6281100000002',
            'status' => WaChannelStatus::Connected, 'position' => 1, 'ai_mode' => AiMode::Off,
            'credentials' => ['base_url' => 'https://gw.example.com', 'api_key' => 'k', 'signing_secret' => 's'],
        ]));
    }

    protected function tearDown(): void
    {
        GatewayUrlGuard::resolveUsing(null);
        parent::tearDown();
    }

    private function in(callable $fn, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->run($tenant ?? $this->tenant, $fn);
    }

    private function text(string $text): array
    {
        return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    private function says(string $text, string $type = 'text', ?array $media = null): WaMessage
    {
        return $this->in(fn () => app(HandleInboundWhatsApp::class)->message($this->channel, new InboundMessage(
            'in-'.++$this->n, PhoneNumber::normalize('6289900001234'), $type, $text, $media, CarbonImmutable::now(), 'Sari',
        )));
    }

    private function enable(bool $ai = false): void
    {
        ReviewSettings::set($this->tenant, 'reviews', true);
        ReviewSettings::set($this->tenant->refresh(), 'reviews_ai', $ai);
        $this->tenant->refresh();
    }

    private function buyer(bool $delivered = true): Lead
    {
        $this->says('Halo kak');

        return $this->in(function () use ($delivered) {
            $lead = Lead::query()->firstOrFail();
            $lead->forceFill(['name' => 'Sari Wulandari', 'property_id' => $this->kaos->id, 'variant' => 'Hitam',
                'shipping_address' => 'Jl. Melati No. 5 RT 02/RW 03', 'shipping_address_parts' => ['kota' => 'Kota Malang', 'kecamatan' => 'Klojen']])->save();

            if ($delivered) {
                Shipment::query()->create(['lead_id' => $lead->id, 'provider' => 'everpro', 'client_order_no' => 'X-'.$lead->id, 'state' => Shipment::SHIPPED,
                    'awb' => 'JNE0012345678', 'status' => ShipmentStatus::DELIVERED, 'final_at' => now()->subDay()]);
            }

            return $lead->fresh();
        });
    }

    private function photoFile(): string
    {
        $image = imagecreatetruecolor(20, 20);
        ob_start();
        imagejpeg($image);
        $path = 'reviews/'.$this->tenant->id.'/'.++$this->n.'.jpg';
        Storage::disk('local')->put($path, (string) ob_get_clean());

        return $path;
    }

    private function review(array $attributes = []): CustomerReview
    {
        return $this->in(fn () => CustomerReview::query()->create($attributes + [
            'property_id' => $this->kaos->id, 'variant' => 'Hitam', 'kind' => CustomerReview::QUOTE, 'quote' => 'Bahannya adem, mantap kak',
            'source' => 'upload', 'status' => CustomerReview::APPROVED, 'permission' => 'granted',
        ]));
    }

    /** @return list<array> the gateway sends: [type, text] */
    private function gatewaySends(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_contains($r->url(), 'gw.example.com'))
            ->map(fn (Request $r) => [$r->data()['type'] ?? null, $r->data()['text'] ?? null])->values()->all();
    }

    public function test_it_is_off_by_default_and_collects_nothing(): void
    {
        $this->assertFalse(ReviewSettings::enabled($this->tenant));
        $this->assertFalse(ReviewSettings::aiSends($this->tenant));
        $this->buyer();

        $this->says('Kaosnya bagus banget kak, mantap!');

        $this->assertSame(0, $this->in(fn () => CustomerReview::query()->count()));
        $this->actingInTenant($this->adminOf($this->tenant), $this->tenant);
        $this->assertFalse(CustomerReviews::shouldRegisterNavigation(), 'No menu until switched on.');
        $this->assertTrue(CustomerReviews::canAccess(), 'The admin opens it from Pengaturan & Alat to switch it on.');
    }

    public function test_hiding_names_numbers_addresses_and_resi(): void
    {
        $lead = $this->buyer();

        $masked = $this->in(fn () => ReviewText::mask("Makasih kak, Sari Wulandari puas!\nWA 0812-3456-7890, email sari@contoh.com\nJl. Melati No. 5 RT 02/RW 03\nresi JNE0012345678 sudah sampai", $lead));

        foreach (['Sari', 'Wulandari', '0812', 'sari@contoh.com', 'Melati', 'JNE0012345678'] as $secret) {
            $this->assertStringNotContainsString($secret, $masked);
        }
        $this->assertStringContainsString('S*** W*** puas!', $masked);
        $this->assertSame('S*** W***', ReviewText::initials('Sari Wulandari'));

        $this->assertTrue(ReviewText::praise('Kaosnya bagus banget kak, adem'));
        $this->assertFalse(ReviewText::praise('Bagus sih tapi jahitannya rusak'), 'A complaint is never praise.');
        $this->assertFalse(ReviewText::praise('Mantap, ini bukti transfernya'), 'Payment words are never a candidate.');
        $this->assertFalse(ReviewText::praise('Bagus kak, kirim ke Jl. Mawar no 3'), 'An address is never a candidate.');
        $this->assertFalse(ReviewText::praise('Bagus gak kak?'), 'A question is not praise.');

        foreach (['Ori kak?', 'bahannya bagus?', 'takut tidak sesuai kak', 'ada testimoni?', 'Sudah ada yang beli?'] as $doubt) {
            $this->assertTrue(ReviewText::doubt($doubt), $doubt);
        }
        $this->assertFalse(ReviewText::doubt('Berapa ongkir ke Malang?'));

        $path = $this->in(fn () => ChatPicture::draw(collect([$this->says('Mantap kak, Sari suka. Hubungi 081234567890')]), $lead, 'Quicker Sport', $this->tenant->id));
        $this->assertNotFalse(@imagecreatefromstring(Storage::disk('local')->get($path)), 'A real PNG is drawn.');
    }

    public function test_candidates_only_from_delivered_buyers_and_never_complaints_proofs_or_addresses(): void
    {
        $this->enable();
        $lead = $this->buyer();

        $this->says('Kaosnya bagus banget kak, adem dipakai lari 👍');
        $this->says('Kak barangnya rusak, jahitannya lepas');
        $this->says('Ini bukti transfer ya kak, mantap');
        $this->says('Bagus kak, nanti kirim ke Jl. Mawar No. 3 ya');

        $reviews = $this->in(fn () => CustomerReview::query()->get());
        $this->assertCount(1, $reviews);
        $this->assertSame([CustomerReview::QUOTE, CustomerReview::CANDIDATE, 'auto', $lead->id, $this->kaos->id, 'Hitam'],
            [$reviews[0]->kind, $reviews[0]->status, $reviews[0]->source, $reviews[0]->lead_id, $reviews[0]->property_id, $reviews[0]->variant]);
        $this->assertFalse($reviews[0]->isSendable(), 'Never approved on its own.');
    }

    public function test_no_candidate_before_the_parcel_arrived(): void
    {
        $this->enable();
        $this->buyer(delivered: false);

        $this->says('Wah bagus banget kak, mantap');

        $this->assertSame(0, $this->in(fn () => CustomerReview::query()->count()));
    }

    public function test_only_approved_reviews_the_buyer_allowed_are_sent(): void
    {
        $this->enable();
        $lead = $this->buyer();
        $conversation = $this->in(fn () => $lead->conversation()->first());
        $admin = $this->adminOf($this->tenant);
        $sender = app(ReviewSender::class);

        foreach ([['status' => CustomerReview::CANDIDATE], ['permission' => 'none'], ['permission' => 'requested'], ['permission' => 'revoked']] as $state) {
            $review = $this->review($state);

            try {
                $this->in(fn () => $sender->send($conversation, $admin, $review));
                $this->fail('Sent although '.json_encode($state));
            } catch (WhatsAppException) {
                $this->assertSame(0, $this->in(fn () => WaMessage::query()->where('direction', 'out')->count()));
            }
        }

        $photo = $this->review(['kind' => CustomerReview::PHOTO, 'quote' => null, 'path' => $this->photoFile(), 'original_name' => 'review.jpg']);
        $this->in(fn () => $sender->send($conversation, $admin, $photo));
        $this->assertSame([['image', 'Ulasan pembeli kami untuk Kaos Lari (Hitam) 😊']], $this->gatewaySends());

        ReviewSettings::set($this->tenant, 'reviews', false);
        $this->expectException(WhatsAppException::class);
        $this->in(fn () => $sender->send($conversation, $admin, $photo));
    }

    public function test_the_permission_request_goes_only_on_click_with_the_admins_text_and_a_yes_allows(): void
    {
        $this->enable();
        $lead = $this->buyer();
        $this->says('Kaosnya bagus banget kak, adem');
        $review = $this->in(fn () => CustomerReview::query()->sole());
        $this->assertSame([], $this->gatewaySends(), 'Nothing is sent by itself.');

        $this->actingInTenant($this->adminOf($this->tenant), $this->tenant);
        Livewire::test(CustomerReviews::class)
            ->callTableAction('approve', $review, ['property_id' => $this->kaos->id, 'variant' => 'Hitam'])
            ->set('status', CustomerReview::APPROVED)
            ->callTableAction('askPermission', $review, ['text' => 'Kak Sari, boleh ulasannya kami tampilkan? Balas YA ya.'])
            ->assertHasNoTableActionErrors();

        $this->assertSame([['text', 'Kak Sari, boleh ulasannya kami tampilkan? Balas YA ya.']], $this->gatewaySends());
        $this->assertSame(['approved', 'requested'], [$review->fresh()->status, $review->fresh()->permission]);

        $this->says('Ya kak boleh');

        $this->assertSame('granted', $review->fresh()->permission);
        $this->assertSame(1, $this->in(fn () => CustomerReview::query()->count()), 'The yes is not a new candidate.');

        Livewire::test(CustomerReviews::class)->set('status', CustomerReview::APPROVED)->callTableAction('revoke', $review);
        $this->assertSame('revoked', $review->fresh()->permission);
    }

    public function test_the_ai_sends_at_most_two_reviews_once_per_conversation_and_never_to_a_complaint(): void
    {
        $this->enable(ai: true);
        $this->buyer();
        $this->in(fn () => Lead::query()->firstOrFail()->conversation->forceFill(['reviews_sent_at' => null])->save());
        $this->review(['quote' => 'Adem banget, mantap', 'variant' => 'Putih']);
        $hitam = $this->review(['kind' => CustomerReview::PHOTO, 'quote' => null, 'path' => $this->photoFile(), 'original_name' => 'r.jpg']);
        $this->review(['quote' => 'Jahitan rapi', 'variant' => 'Hitam']);
        $this->review(['quote' => 'Belum disetujui', 'status' => CustomerReview::CANDIDATE]);
        $this->in(fn () => $this->channel->forceFill(['ai_mode' => AiMode::Auto])->save());
        $this->ai = [$this->text('Original kak, bahan dryfit. Ini ulasan dari pembeli kami ya kak 😊')];

        $ask = $this->says('Ori kak?');

        $draft = $this->in(fn () => AiDraft::query()->where('message_id', $ask->id)->first());
        $this->assertSame(AiDraft::SENT, $draft->status);
        $sends = $this->gatewaySends();
        $this->assertCount(3, $sends, json_encode($sends));
        $this->assertSame('image', $sends[1][0], 'The Hitam photo first.');
        $this->assertStringContainsString('“Jahitan rapi”', (string) $sends[2][1]);
        $this->assertStringContainsString('ulasan asli', json_encode(collect(Http::recorded())->first(fn ($p) => str_contains($p[0]->url(), 'anthropic'))[0]->data()['system']));
        $this->assertNotNull($this->in(fn () => Lead::query()->first()->conversation->reviews_sent_at));

        $this->ai = [$this->text('Bahannya adem kak.')];
        $this->says('Bahannya bagus?');
        $this->assertCount(4, $this->gatewaySends(), 'Once per conversation.');
        $this->assertNotNull($hitam->fresh());
    }

    public function test_the_ai_sends_nothing_with_its_switch_off_or_to_a_complaint(): void
    {
        $this->enable(ai: false);
        $this->buyer();
        $this->review();
        $this->in(fn () => $this->channel->forceFill(['ai_mode' => AiMode::Auto])->save());
        $this->ai = [$this->text('Original kak.')];

        $this->says('Ori kak?');
        $this->assertCount(1, $this->gatewaySends(), 'Only the answer.');

        ReviewSettings::set($this->tenant, 'reviews_ai', true);
        $this->ai = [$this->text('Mohon maaf kak, kami cek dulu ya.')];
        $this->says('Barangnya rusak, ini ori gak sih?');
        $this->assertSame([], array_filter($this->gatewaySends(), fn ($s) => $s[0] === 'image' || str_contains((string) $s[1], 'Ulasan pembeli')), 'A complaint never gets reviews.');
        $this->assertNull($this->in(fn () => Lead::query()->first()->conversation->reviews_sent_at));
    }

    public function test_one_agency_never_sees_or_sends_another_agencys_reviews(): void
    {
        $this->enable();
        $mine = $this->review(['kind' => CustomerReview::PHOTO, 'quote' => null, 'path' => $this->photoFile()]);
        $other = app(ProvisionTenant::class)('Toko Lain', 'toko-lain', User::factory()->create(), 'retail');
        ReviewSettings::set($other, 'reviews', true);

        $this->assertSame(0, $this->in(fn () => CustomerReview::query()->count(), $other));
        $this->assertSame([], $this->in(fn () => ReviewSender::candidates(null)->modelKeys(), $other));

        $this->actingAs($this->adminOf($other))->get(route('reviews.file', $mine))->assertNotFound();
        $this->actingAs($this->adminOf($this->tenant))->get(route('reviews.file', $mine))->assertOk();
    }

    public function test_a_message_becomes_a_chat_picture_review_from_the_inbox(): void
    {
        $this->enable();
        $lead = $this->buyer();
        $praise = $this->says('Kak Sari puas banget, kaosnya adem. WA saya 081234567890');
        $agent = $this->member($this->tenant, Role::Agent);
        $this->in(fn () => $lead->forceFill(['owner_id' => $agent->id])->save());
        $this->in(fn () => CustomerReview::query()->delete());

        $this->actingInTenant($agent, $this->tenant);
        Livewire::test(Inbox::class, ['leadId' => $lead->id])
            ->assertSee('Jadikan review')
            ->mountAction('makeReview', ['message' => $praise->id])
            ->setActionData(['kind' => CustomerReview::CHAT, 'messages' => [$praise->id], 'property_id' => $this->kaos->id, 'variant' => 'Hitam'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $review = $this->in(fn () => CustomerReview::query()->sole());
        $this->assertSame([CustomerReview::CHAT, CustomerReview::CANDIDATE, 'inbox'], [$review->kind, $review->status, $review->source], 'An agent adds a candidate.');
        $this->assertTrue(Storage::disk('local')->exists($review->path));
    }
}
