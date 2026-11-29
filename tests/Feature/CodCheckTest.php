<?php

namespace Tests\Feature;

use App\Actions\GenerateAiReply;
use App\Actions\HandleInboundWhatsApp;
use App\Actions\MoveLeadToStage;
use App\Actions\ProvisionTenant;
use App\Actions\RunFollowUps;
use App\Ai\AiSettings;
use App\Ai\ClosedOrder;
use App\Ai\CodCheck;
use App\Ai\ReplySignals;
use App\Ai\ShopTools;
use App\Automation\StageAutomation;
use App\Enums\AiMode;
use App\Enums\MessageStatus;
use App\Enums\WaChannelStatus;
use App\Enums\WaChannelType;
use App\Filament\Pages\AiModes;
use App\Models\AiDraft;
use App\Models\ConversionEvent;
use App\Models\FollowUpRule;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Property;
use App\Models\Shipment;
use App\Models\Stage;
use App\Models\Tenant;
use App\Models\TrackingSetting;
use App\Models\User;
use App\Models\WaChannel;
use App\Models\WaMessage;
use App\Shipping\Carriers\ShipmentStatus;
use App\Support\CurrentTenant;
use App\Support\PhoneNumber;
use App\WhatsApp\GatewayUrlGuard;
use App\WhatsApp\InboundMessage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Prompt Q (29-11-2026): with "Konfirmasi ulang sebelum closing COD" on, a COD order the AI closes takes two replies
 * from the buyer: choosing COD gets the system's order check, and only an OK to that check records the order (lead
 * #1235 was closed on a single "Cod"). Transfer orders, and agencies with the switch off, are exactly as before.
 */
class CodCheckTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $shop;

    private Property $kaos;

    private WaChannel $channel;

    /** @var list<array> Messages API responses, served in order */
    private array $ai = [];

    private int $n = 0;

    private const FORM_MESSAGE = "Halo admin, saya Sari mau order Kaos Lari:\nVarian: Hitam\nJumlah: 2\nAlamat: Jl. Sam Ratulangi No. 12 RT 002/RW 001, Wenang Utara, Wenang, Kota Manado\nMohon info total dan ongkirnya.";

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
            'api.anthropic.com/*' => fn () => ($next = array_shift($this->ai)) === 'fail' ? Http::response(['error' => ['message' => 'overloaded']], 529) : Http::response($next ?? $this->text('Baik, Kak.')),
            'gw.example.com/*' => fn () => Http::response(['id' => 'g'.++$this->n]),
            '*' => Http::response([]),
        ]);
    }

    protected function tearDown(): void
    {
        GatewayUrlGuard::resolveUsing(null);
        parent::tearDown();
    }

    // ---- Helpers -----------------------------------------------------------------------------------------------

    private function inShop(callable $fn, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->run($tenant ?? $this->shop, $fn);
    }

    private function switchOn(?Tenant $tenant = null): void
    {
        $tenant ??= $this->shop;
        $tenant->forceFill(['ai_settings' => array_merge((array) $tenant->fresh()->ai_settings, ['cod_check' => true])])->save();
        $this->shop->refresh();
    }

    private function text(string $text): array
    {
        return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    private function tool(string $name, array $input = []): array
    {
        return ['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'tu_'.++$this->n, 'name' => $name, 'input' => $input]]];
    }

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

    private function manado(): array
    {
        return [
            'shipping_address' => 'Jl. Sam Ratulangi No. 12 RT 002/RW 001, Kel. Wenang Utara, Kec. Wenang, Kota Manado, Sulawesi Utara 95111',
            'shipping_province' => 'Sulawesi Utara',
            'shipping_address_parts' => ['kelurahan' => 'Wenang Utara', 'kecamatan' => 'Wenang', 'kota' => 'Kota Manado', 'provinsi' => 'Sulawesi Utara', 'kode_pos' => '95111'],
        ];
    }

    /** A buyer who wrote once (AI off), with what a form filled in; the AI is on from now. */
    private function buyer(array $lead = [], AiMode $mode = AiMode::Auto): Lead
    {
        $this->says('Halo kak');

        return $this->inShop(function () use ($lead, $mode) {
            $row = Lead::query()->firstOrFail();
            $row->forceFill($lead + ['name' => 'Sari', 'property_id' => $this->kaos->id, 'quantity' => 2, 'variant' => 'Hitam'] + $this->manado())->save();
            $this->channel->forceFill(['ai_mode' => $mode])->save();

            return $row->fresh();
        });
    }

    /** The form's opening message: the system writes the draft order and sends its fixed summary (step 1, unchanged). */
    private function rincian(): Lead
    {
        $lead = $this->buyer();
        $this->ai = [$this->cut(), $this->cut()];
        $this->says(self::FORM_MESSAGE);
        $this->assertStringContainsString('Pesanan sudah kami catat sebagai draft', $this->last());

        return $lead;
    }

    /** A summary the chat sent (by an agent, or the AI earlier). */
    private function summary(Lead $lead, string $body): void
    {
        $this->inShop(fn () => $lead->conversation()->first()->messages()->create([
            'channel_id' => $this->channel->id, 'direction' => 'out', 'type' => 'text', 'body' => $body, 'status' => MessageStatus::Sent, 'sent_at' => now(),
        ]));
    }

    private function draftFor(WaMessage $m): ?AiDraft
    {
        return $this->inShop(fn () => AiDraft::query()->where('message_id', $m->getKey())->first());
    }

    /** @return list<string> */
    private function sent(): array
    {
        return $this->inShop(fn () => WaMessage::query()->where('direction', 'out')->orderBy('id')->pluck('body')->all());
    }

    private function last(): string
    {
        return (string) collect($this->sent())->last();
    }

    /** @return list<array> the requests the model got */
    private function asked(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_contains($r->url(), 'anthropic'))->map(fn (Request $r) => $r->data())->values()->all();
    }

    private function stageOf(Lead $lead): ?string
    {
        return $this->inShop(fn () => $lead->fresh()->stage?->name);
    }

    private function activities(Lead $lead, string $type): int
    {
        return $this->inShop(fn () => LeadActivity::query()->where('lead_id', $lead->id)->where('type', $type)->count());
    }

    private function recorded(Lead $lead): int
    {
        return $this->activities($lead, 'order_recorded');
    }

    private function purchases(): int
    {
        return $this->inShop(fn () => ConversionEvent::query()->where('event_name', 'Purchase')->count());
    }

    private function tracking(): void
    {
        $this->inShop(fn () => TrackingSetting::create([
            'meta_pixel_id' => '1234567890',
            'credentials' => ['meta_capi_token' => 'meta-secret'],
            'pipeline_events' => ['enabled' => true, 'hot' => null, 'stages' => [
                Stage::query()->where('name', 'Order masuk')->value('id') => 'InitiateCheckout',
                Stage::query()->where('name', 'Dikemas & dikirim')->value('id') => 'Purchase',
            ]],
        ]));
    }

    private function assertIsCheck(string $body): void
    {
        $this->assertStringStartsWith('*Konfirmasi pesanan*', $body);
        $this->assertStringEndsWith(CodCheck::CLOSING, $body);
    }

    // ---- The two replies ----------------------------------------------------------------------------------------

    public function test_cod_gets_the_check_and_only_ok_to_it_records_the_order_once(): void
    {
        $this->switchOn();
        $this->tracking();
        $lead = $this->rincian();
        $this->assertSame('Order masuk', $this->stageOf($lead));
        $calls = count($this->asked());

        $cod = $this->says('Cod');

        // The check is the system's, with no model asked for it.
        $this->assertCount($calls, $this->asked());
        $this->assertSame(AiDraft::SENT, $this->draftFor($cod)->status);
        $check = $this->last();
        $this->assertIsCheck($check);
        $this->assertSame(implode("\n", [
            '*Konfirmasi pesanan*',
            'Kaos Lari (Hitam) x 2',
            'Penerima: Sari',
            'No. HP: 081234567890',
            'Alamat: Jl. Sam Ratulangi No. 12 RT 002/RW 001, Kel. Wenang Utara, Kec. Wenang, Kota Manado, Sulawesi Utara 95111',
            'Harga: Rp 178.000',
            'Ongkir JNE REG: Rp 62.000',
            '*Total bayar: Rp 240.000*',
            'Pembayaran: *COD* (bayar saat paket diterima)',
            '',
            'Mohon diperiksa kembali pesanannya. Jika sudah sesuai, balas *OK* atau *SESUAI*. Setelah itu kami langsung lanjut proses pengirimannya.',
        ]), $check);
        $this->assertSame(0, $this->recorded($lead));
        $this->assertSame('Order masuk', $this->stageOf($lead), 'The lead stays where it is before the OK.');
        $this->assertSame(0, $this->purchases());
        $this->assertSame(1, $this->activities($lead, CodCheck::SENT));
        $state = $this->inShop(fn () => LeadActivity::query()->where('type', CodCheck::SENT)->first());
        $this->assertSame($this->inShop(fn () => WaMessage::query()->where('direction', 'out')->max('id')), $state->meta['message_id']);

        $this->ai = [$this->text('Siap kak, pesanannya kami catat. Total Rp 240.000 dibayar saat paket diterima, segera kami kemas ya.')];
        $ok = $this->says('ok');

        $this->assertSame(AiDraft::SENT, $this->draftFor($ok)->status);
        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame('Dikemas & dikirim', $this->stageOf($lead));
        $this->assertSame('cod', $lead->fresh()->payment_type);
        $this->assertSame(1, $this->purchases());
        $this->assertStringContainsString('PESANAN SUDAH DICATAT', collect($this->asked())->last()['system']);

        // A second OK records nothing more, and no check goes out again.
        $this->says('oke kak');
        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame(1, $this->purchases());
        $this->assertSame(1, $this->activities($lead, CodCheck::SENT));
    }

    public function test_ok_right_after_the_first_summary_records_nothing_and_sends_the_check(): void
    {
        $this->switchOn();
        $lead = $this->buyer(['payment_type' => 'cod', 'courier' => 'JNE REG']);
        $this->summary($lead, 'Ringkasan pesanan: Kaos Lari Hitam x2, ongkir JNE REG Rp 62.000, total Rp 240.000, bayar di tempat (COD). Sudah sesuai kak?');

        $this->says('Ok');

        $this->assertSame(0, $this->recorded($lead));
        $this->assertIsCheck($this->last());
        $this->assertSame([], $this->asked());

        $this->says('Sesuai kak');
        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame('Dikemas & dikirim', $this->stageOf($lead));
    }

    public function test_cod_ok_and_sesuai_cod_as_the_first_reply_still_get_the_check(): void
    {
        $this->switchOn();

        foreach (['COD ok', 'sesuai, COD', 'cod aja kak', 'Bayar di tempat'] as $reply) {
            $this->assertTrue(CodCheck::choosesCod($reply), $reply);
        }

        foreach (['COD bisa?', 'cod, tapi warnanya ganti merah', 'transfer aja', 'COD atau transfer?'] as $reply) {
            $this->assertFalse(CodCheck::choosesCod($reply), $reply);
        }

        $lead = $this->rincian();
        $this->says('sesuai, COD');

        $this->assertIsCheck($this->last());
        $this->assertSame(0, $this->recorded($lead));

        // "ok COD" to the check itself is the OK.
        $this->says('ok COD');
        $this->assertSame(1, $this->recorded($lead));
    }

    public function test_a_question_in_the_middle_is_answered_with_a_reminder_and_its_ok_sends_the_check_again(): void
    {
        $this->switchOn();
        $lead = $this->rincian();
        $this->says('COD');

        $this->ai = [$this->text('Estimasi sampai 3-4 hari kerja ke Manado kak.')];
        $question = $this->says('Berapa lama sampainya kak?');

        $this->assertSame(AiDraft::SENT, $this->draftFor($question)->status);
        $this->assertStringContainsString('PESAN KONFIRMASI PESANAN COD sudah dikirim', collect($this->asked())->last()['system']);
        $this->assertSame("Estimasi sampai 3-4 hari kerja ke Manado kak.\n\n".CodCheck::REMINDER, $this->last());
        $this->assertSame(0, $this->recorded($lead));

        // This "ok" may answer the estimate: the check goes out again, short, and the order waits.
        $calls = count($this->asked());
        $this->says('ok');
        $this->assertSame(0, $this->recorded($lead));
        $this->assertCount($calls, $this->asked());
        $this->assertStringContainsString('Untuk memastikan, pesanan *COD* kakak: Kaos Lari (Hitam) x 2', $this->last());
        $this->assertStringContainsString('*Total bayar: Rp 240.000*', $this->last());
        $this->assertStringEndsWith(CodCheck::CLOSING, $this->last());

        $this->says('ok');
        $this->assertSame(1, $this->recorded($lead));
    }

    public function test_a_new_address_or_variant_sends_the_check_again_with_the_new_data(): void
    {
        $this->switchOn();
        $lead = $this->rincian();
        $this->says('Cod');

        $this->ai = [
            $this->tool(ShopTools::RECORD, ['status' => 'konfirmasi', 'pembayaran' => 'cod', 'nama' => 'Sari', 'items' => [['product_id' => $this->kaos->id, 'varian' => 'Biru', 'jumlah' => 1]],
                'alamat' => 'Jl. Pierre Tendean No. 5 RT 003/RW 002, Kel. Wenang Selatan', 'kota' => 'Kota Manado', 'provinsi' => 'Sulawesi Utara', 'kecamatan' => 'Wenang']),
            $this->text(''),
        ];
        $change = $this->says('Eh ganti warna biru 1 aja kak, kirim ke Jl. Pierre Tendean No. 5 RT 003/RW 002, Wenang Selatan');

        $this->assertSame(AiDraft::SENT, $this->draftFor($change)->status);
        $check = $this->last();
        $this->assertIsCheck($check);
        $this->assertStringContainsString('Kaos Lari (Biru) x 1', $check);
        $this->assertStringContainsString("Alamat: Jl. Pierre Tendean No. 5 RT 003/RW 002, Kel. Wenang Selatan, Kota Manado, Sulawesi Utara\n", $check);
        $this->assertSame(0, $this->recorded($lead), 'The model asking for the order records nothing.');
        $this->assertSame(2, $this->activities($lead, CodCheck::SENT));
        $toolResult = collect($this->asked()[count($this->asked()) - 1]['messages'])->last()['content'][0]['content'];
        $this->assertStringContainsString('menunggu_konfirmasi_cod', $toolResult);

        $this->says('Sesuai');
        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame('Biru', $lead->fresh()->variant);
        $this->assertStringContainsString('Pierre Tendean', $lead->fresh()->shipping_address);
    }

    public function test_the_model_recording_cod_before_the_check_is_held_and_its_words_are_not_sent(): void
    {
        $this->switchOn();
        $lead = $this->rincian();
        $this->ai = [
            $this->tool(ShopTools::RECORD, ['status' => 'konfirmasi', 'pembayaran' => 'cod', 'nama' => 'Sari', 'items' => [['product_id' => $this->kaos->id, 'varian' => 'Hitam', 'jumlah' => 2]],
                'alamat' => 'Jl. Sam Ratulangi No. 12 RT 002/RW 001, Kel. Wenang Utara', 'kota' => 'Kota Manado', 'provinsi' => 'Sulawesi Utara']),
            $this->text('Siap kak, pesanan COD sudah kami catat dan segera dikemas!'),
        ];

        $this->says('Mau COD ya kak, alamat sudah benar');

        $this->assertSame(0, $this->recorded($lead));
        $this->assertSame('Order masuk', $this->stageOf($lead));
        $this->assertIsCheck($this->last(), 'Only the system check goes out, not the model\'s "sudah kami catat".');
        $this->assertStringContainsString(CodCheck::RULE, $this->asked()[count($this->asked()) - 2]['system']);
    }

    public function test_a_failing_model_still_sends_the_check_from_the_system(): void
    {
        $this->switchOn();
        $lead = $this->rincian();
        $this->ai = ['fail', 'fail'];

        $cod = $this->says('COD kak, alamat sudah benar ya');

        $this->assertSame(AiDraft::SENT, $this->draftFor($cod)->status);
        $this->assertIsCheck($this->last());
        $this->assertSame(0, $this->activities($lead, 'ai_handoff'));
        $this->assertSame(0, $this->recorded($lead));
    }

    // ---- Prompt R: more words count as the OK to a waiting check --------------------------------------------

    public function test_the_ok_words_of_a_waiting_check(): void
    {
        $yes = ['kirim', 'kirim aja', 'dikirim ya', 'ya kirim', 'ok kirim', 'baik kirim', 'proses', 'oke proses', 'silahkan di proses', 'silakan di proses',
            'lanjutkan', 'ditunggu', 'di tunggu', 'di kirim', 'di proses', 'prosess', 'kirimkan', 'diproses', 'siap kak ditunggu', 'baik kak aman', 'aman',
            'sdh sesuai', 'ok sdh sesuai', 'segera kirim', 'kirim kak', 'cod, proses ya gan', 'kirimm', 'okee', 'di tunggu kakak',
            'ok siap kirim kak', 'ya sudah sesuai, proses aja ya min', 'baik lanjutkan kirim gan 🙏', 'kirim ok', 'siap, ditunggu paketnya',
            // More than five words (ReplySignals::acknowledgement stops at five).
            'ok siap kak sudah sesuai, silahkan di proses ya min', 'mohon segera dikirim paketnya ya kak, sudah sesuai', 'ok COD', 'Sesuai', '👍'];
        $no = ['kirim foto dulu', 'kirim besok ya', 'proses tapi warnanya hitam', 'jangan dikirim', 'Baik kirim meki', 'kirim tanggal 2', 'kirim gambar',
            'kirim rekening', 'kirim resi', 'tunggu dulu', 'nanti aja ya', 'ok sebentar', 'batal', 'cancel kak', 'pending dulu', 'tahan dulu', 'kirim kapan',
            'proses?', 'ga jadi', 'gak usah', 'tdk jadi', 'belum', 'blm sesuai', 'ntar ya', 'kirim senin', 'kirim jam 5', 'habis gajian kirim', 'ganti alamat',
            'ubah jumlah', 'salah warna', 'tambah 1', 'kurang 1', 'apakah bisa dikirim', 'bisa kah dikirim hari ini', 'terima kasih', 'sebentar ya kak',
            'ok siap kak sudah sesuai silahkan di proses ya min langsung kirim ditunggu paketnya kak', // 13 words
        ];

        foreach ($yes as $reply) {
            $this->assertTrue(CodCheck::agrees($reply), $reply);
        }

        foreach ($no as $reply) {
            $this->assertFalse(CodCheck::agrees($reply), $reply);
        }

        // Every other flow keeps ReplySignals as it is.
        foreach (['kirim aja', 'silahkan di proses', 'ok siap kak sudah sesuai, silahkan di proses ya min'] as $reply) {
            $this->assertFalse(ReplySignals::confirmation($reply), $reply);
        }
    }

    public function test_kirim_aja_to_the_check_records_the_order_and_an_unclear_word_waits(): void
    {
        $this->switchOn();
        $lead = $this->rincian();
        $this->says('Cod');

        // "Baik kirim meki": a word the rules do not know goes to the model, and the check keeps waiting.
        $this->ai = [$this->text('Siap kak.')];
        $this->says('Baik kirim meki');
        $this->assertSame(0, $this->recorded($lead));
        $this->assertNotNull($this->inShop(fn () => CodCheck::pending($lead->fresh())));

        // Its answer came after the check: the OK now gets the short check again, then counts.
        $this->says('kirim aja kak');
        $this->assertSame(0, $this->recorded($lead));
        $this->assertStringEndsWith(CodCheck::CLOSING, $this->last());

        $this->says('ok siap kak sudah sesuai, silahkan di proses ya min');
        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame('Dikemas & dikirim', $this->stageOf($lead));
    }

    public function test_the_extra_words_record_nothing_without_a_waiting_check_or_with_the_switch_off(): void
    {
        // Switch on, no check sent yet: "kirim aja" to the first summary is no OK (the model answers, nothing is recorded).
        $this->switchOn();
        $lead = $this->buyer(['payment_type' => 'cod', 'courier' => 'JNE REG']);
        $this->summary($lead, 'Ringkasan pesanan: Kaos Lari Hitam x2, ongkir JNE REG Rp 62.000, total Rp 240.000, bayar di tempat (COD). Sudah sesuai kak?');
        $this->ai = [$this->text('Baik kak.')];
        $this->says('kirim aja');
        $this->assertSame(0, $this->recorded($lead));
        $this->assertSame(0, $this->activities($lead, CodCheck::SENT));

        // Switch off: as before, "silahkan di proses" is no yes either.
        $this->shop->forceFill(['ai_settings' => array_merge((array) $this->shop->ai_settings, ['cod_check' => false])])->save();
        $this->summary($lead, 'Ringkasan pesanan: Kaos Lari Hitam x2, ongkir JNE REG Rp 62.000, total Rp 240.000, bayar di tempat (COD). Sudah sesuai kak?');
        $this->ai = [$this->text('Baik kak.')];
        $this->says('silahkan di proses');
        $this->assertSame(0, $this->recorded($lead));
    }

    // ---- Transfer ---------------------------------------------------------------------------------------------

    public function test_transfer_is_exactly_as_before_with_no_extra_message(): void
    {
        $this->switchOn();
        $lead = $this->buyer();
        $this->summary($lead, 'Rincian pesanan kak: Kaos Lari Hitam x2 Rp 178.000 + ongkir SiCepat REG Rp 80.000 = total Rp 258.000. Pembayaran via transfer ya. Mohon konfirmasinya.');
        $this->ai = [$this->tool(ReplySignals::HANDOFF_TOOL, ['alasan' => 'tidak yakin'])];
        $before = count($this->sent());

        $this->says('Sesuai kak');

        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame('Menunggu pembayaran', $this->stageOf($lead));
        $this->assertSame('transfer', $lead->fresh()->payment_type);
        $this->assertCount($before + 1, $this->sent(), 'One reply, no check.');
        $this->assertStringContainsString('Totalnya Rp 258.000', $this->last());
        $this->assertSame(0, $this->activities($lead, CodCheck::SENT));
    }

    public function test_cod_to_transfer_drops_the_check_and_transfer_to_cod_gets_one(): void
    {
        $this->switchOn();
        $lead = $this->rincian();
        $this->says('COD');
        $order = ['nama' => 'Sari', 'items' => [['product_id' => $this->kaos->id, 'varian' => 'Hitam', 'jumlah' => 2]],
            'alamat' => 'Jl. Sam Ratulangi No. 12 RT 002/RW 001, Kel. Wenang Utara', 'kota' => 'Kota Manado', 'provinsi' => 'Sulawesi Utara'];

        // COD to transfer: the check is cancelled and the transfer order is recorded as it always was.
        $this->ai = [$this->tool(ShopTools::RECORD, ['status' => 'konfirmasi', 'pembayaran' => 'transfer'] + $order), $this->text('Siap kak, pesanan dicatat. Silakan transfer Rp 240.000 ya kak.')];
        $this->says('Transfer aja deh kak');

        $this->assertSame(1, $this->activities($lead, CodCheck::CANCELLED));
        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame('Menunggu pembayaran', $this->stageOf($lead));
        $this->assertStringNotContainsString(CodCheck::REMINDER, $this->last());

        // Transfer to COD before paying: the check, and the COD order only after its OK.
        $this->ai = [$this->tool(ShopTools::RECORD, ['status' => 'konfirmasi', 'pembayaran' => 'cod'] + $order), $this->text('')];
        $this->says('Maaf kak, jadinya COD saja boleh?');

        $this->assertIsCheck($this->last());
        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame('Menunggu pembayaran', $this->stageOf($lead));

        $this->says('OK');
        $this->assertSame(2, $this->recorded($lead));
        $this->assertSame('Dikemas & dikirim', $this->stageOf($lead));
        $this->assertSame('cod', $lead->fresh()->payment_type);
    }

    // ---- Other rules --------------------------------------------------------------------------------------------

    public function test_a_konfirmasi_admin_zone_goes_to_a_person_without_a_check(): void
    {
        $this->switchOn();
        $lead = $this->buyer(['shipping_address' => 'Jl. Raya Abepura No. 3 RT 1/RW 2, Kota Jayapura', 'shipping_province' => 'Papua', 'shipping_address_parts' => null, 'courier' => 'JNE REG']);
        $this->summary($lead, 'Rincian pesanan: Kaos Lari Hitam x2 Rp 178.000, ongkir ke Jayapura dicek admin dulu ya kak. Mau transfer atau COD?');

        $cod = $this->says('COD');

        $this->assertSame(AiDraft::HANDOFF, $this->draftFor($cod)->status);
        $this->assertSame(GenerateAiReply::SHIPPING_ADMIN, $this->draftFor($cod)->reason);
        $this->assertSame(0, $this->activities($lead, CodCheck::SENT));
        $this->assertSame(0, $this->recorded($lead));
    }

    public function test_the_hourly_limit_never_stops_the_check_or_its_closing_reply(): void
    {
        $this->switchOn();
        $lead = $this->rincian();
        // Four more automatic replies this hour: five in all with the summary.
        foreach (range(1, 4) as $i) {
            // A minute apart, as a person writes (fast replies in a row look like another business's bot).
            $this->travel(2)->minutes();
            $this->ai = [$this->text('Bisa kak, ada ukuran L juga.')];
            $this->says('Ada ukuran lain kak '.$i);
        }
        $this->assertSame(GenerateAiReply::MAX_AUTO_PER_HOUR, $this->inShop(fn () => AiDraft::query()->where('status', AiDraft::SENT)->count()));

        // The last message is no summary now: the model asks for the COD order and the system's check goes out.
        $this->travel(2)->minutes();
        $this->ai = [$this->tool(ShopTools::RECORD, ['status' => 'konfirmasi', 'pembayaran' => 'cod', 'nama' => 'Sari', 'items' => [['product_id' => $this->kaos->id, 'varian' => 'Hitam', 'jumlah' => 2]],
            'alamat' => 'Jl. Sam Ratulangi No. 12 RT 002/RW 001, Kel. Wenang Utara', 'kota' => 'Kota Manado', 'provinsi' => 'Sulawesi Utara']), $this->text('')];
        $cod = $this->says('COD');
        $this->assertSame(AiDraft::SENT, $this->draftFor($cod)->status, (string) $this->draftFor($cod)->reason);

        $this->travel(2)->minutes();
        $ok = $this->says('ok');
        $this->assertSame(AiDraft::SENT, $this->draftFor($ok)->status);
        $this->assertSame(1, $this->recorded($lead));

        // Anything else still waits once the limit is reached.
        $this->travel(2)->minutes();
        $this->ai = [$this->text('Sama-sama kak.')];
        $this->assertSame(AiDraft::PENDING, $this->draftFor($this->says('Makasih ya kak, ditunggu'))->status);
    }

    public function test_the_draft_mode_prepares_the_check_and_sending_it_starts_the_wait(): void
    {
        $this->switchOn();
        $lead = $this->rincian();
        $this->channel->forceFill(['ai_mode' => AiMode::Draft])->save();

        $cod = $this->says('Cod');

        $draft = $this->draftFor($cod);
        $this->assertSame(AiDraft::PENDING, $draft->status);
        $this->assertIsCheck($draft->body);
        $this->assertSame(CodCheck::ACTION, $draft->actions[0]['type']);
        $this->assertSame(0, $this->activities($lead, CodCheck::SENT), 'Nothing waits before an agent sends it.');
    }

    public function test_the_order_masuk_follow_up_reminds_a_silent_buyer_to_answer_ok(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00', 'Asia/Jakarta'));
        $this->switchOn();
        $lead = $this->rincian();
        $this->inShop(fn () => FollowUpRule::create(['name' => 'Order masuk H+1', 'stage_id' => $lead->fresh()->stage_id, 'property_id' => $this->kaos->id,
            'delay_days' => 1, 'send_time' => '09:00', 'body' => 'Halo kak {nama}, pesanannya mau kami proses ya.', 'active' => true]));
        $this->says('Cod');

        $this->travelTo(CarbonImmutable::parse('2026-11-30 09:30', 'Asia/Jakarta'));
        $result = app(RunFollowUps::class)($this->shop);

        $this->assertSame(1, $result['sent']);
        $this->assertSame("Halo kak Sari, pesanannya mau kami proses ya.\n\n".CodCheck::REMINDER, $this->last());
    }

    // ---- The switch ---------------------------------------------------------------------------------------------

    public function test_with_the_switch_off_cod_closes_as_it_does_now(): void
    {
        $lead = $this->rincian();
        $this->ai = [
            $this->tool(ShopTools::RECORD, ['status' => 'konfirmasi', 'pembayaran' => 'cod', 'nama' => 'Sari', 'items' => [['product_id' => $this->kaos->id, 'varian' => 'Hitam', 'jumlah' => 2]],
                'alamat' => 'Jl. Sam Ratulangi No. 12 RT 002/RW 001, Kel. Wenang Utara', 'kota' => 'Kota Manado', 'provinsi' => 'Sulawesi Utara']),
            $this->text('Siap kak, pesanan COD dicatat. Total Rp 240.000 dibayar saat paket diterima.'),
        ];

        $this->says('Cod');

        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame('Dikemas & dikirim', $this->stageOf($lead));
        $this->assertSame('Siap kak, pesanan COD dicatat. Total Rp 240.000 dibayar saat paket diterima.', $this->last());
        $this->assertStringNotContainsString(CodCheck::RULE, collect($this->asked())->last()['system']);
        $this->assertSame(0, $this->activities($lead, CodCheck::SENT));
    }

    // ---- Orders already closed (Prompt S) -----------------------------------------------------------------------

    /** catat_pesanan for the order of rincian(): Kaos Lari Hitam x2 to the Manado address. */
    private function order(array $input = []): array
    {
        return $this->tool(ShopTools::RECORD, $input + ['status' => 'konfirmasi', 'pembayaran' => 'cod', 'nama' => 'Sari', 'items' => [['product_id' => $this->kaos->id, 'varian' => 'Hitam', 'jumlah' => 2]],
            'alamat' => 'Jl. Sam Ratulangi No. 12 RT 002/RW 001, Kel. Wenang Utara', 'kota' => 'Kota Manado', 'provinsi' => 'Sulawesi Utara']);
    }

    /** A COD order closed like #1235 before #148: recorded on "Cod", moved to "Dikemas & dikirim", Purchase sent. */
    private function closedCod(): Lead
    {
        $this->tracking();
        $lead = $this->rincian();
        $this->ai = [$this->order(), $this->text('Siap kak, pesanan COD dicatat. Total Rp 240.000 dibayar saat paket diterima.')];
        $this->travel(2)->minutes();
        $this->says('Cod');
        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame('Dikemas & dikirim', $this->stageOf($lead));
        $this->assertSame(1, $this->purchases());

        return $lead;
    }

    /** CS links a tracking number made in the provider's app, and the buyer gets the resi message. */
    private function linkResi(Lead $lead): void
    {
        $this->inShop(fn () => Shipment::query()->create([
            'lead_id' => $lead->id, 'provider' => 'everpro', 'source' => Shipment::MANUAL, 'client_order_no' => 'JL-M-'.++$this->n, 'state' => Shipment::SHIPPED,
            'awb' => 'JX3935126318', 'courier' => 'JNE REG', 'status' => ShipmentStatus::AWB_CREATED, 'is_cod' => true, 'linked_at' => now(),
        ]));
        $this->summary($lead, strtr(StageAutomation::SHIPPED_MESSAGE, ['{nama}' => 'Sari', '{kurir}' => 'JNE REG', '{resi}' => 'JX3935126318', '{lacak}' => 'https://cekresi.com/?noresi=JX3935126318']));
    }

    /** @return list<array> the tool results the model was given in its last request */
    private function toolResults(): array
    {
        return collect(collect($this->asked())->last()['messages'])->pluck('content')->filter(fn ($c) => is_array($c))->flatten(1)
            ->where('type', 'tool_result')->map(fn ($r) => json_decode(is_array($r['content']) ? $r['content'][0]['text'] : $r['content'], true))->values()->all();
    }

    public function test_lead_1235_siap_and_ok_after_the_resi_get_no_check_no_new_record_and_no_purchase(): void
    {
        $lead = $this->closedCod();
        $this->travel(20)->minutes();
        $this->linkResi($lead);
        $this->travel(150)->minutes();
        $this->switchOn();

        // "Siap": the model calls catat_pesanan as on 29-11; nothing is held, recorded or sent by the system.
        $this->ai = [$this->order(), $this->text('Siap kak, pesanannya sudah tercatat dan sedang kami proses ya 🙏')];
        $siap = $this->says('Siap');

        $this->assertSame(AiDraft::SENT, $this->draftFor($siap)->status);
        $this->assertSame('Siap kak, pesanannya sudah tercatat dan sedang kami proses ya 🙏', $this->last());
        $this->assertSame(ClosedOrder::SAME, $this->toolResults()[0]['status']);
        $this->assertStringContainsString('PESANAN SUDAH CLOSING', collect($this->asked())->last()['system']);
        $this->assertStringContainsString('JX3935126318', collect($this->asked())->last()['system']);

        $this->travel(2)->minutes();
        $this->ai = [$this->text('Sama-sama kak 🙏')];
        $this->says('ok');

        foreach ($this->sent() as $body) {
            $this->assertStringNotContainsString('*Konfirmasi pesanan*', (string) $body);
        }
        $this->assertSame(0, $this->activities($lead, CodCheck::SENT));
        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame('Dikemas & dikirim', $this->stageOf($lead));
        $this->assertSame(1, $this->purchases());
    }

    public function test_cs_closing_by_moving_the_stage_without_an_order_record(): void
    {
        $this->switchOn();
        $this->tracking();
        $lead = $this->rincian();
        $this->inShop(fn () => app(MoveLeadToStage::class)($lead->fresh(), Stage::query()->where('name', 'Dikemas & dikirim')->firstOrFail(), $this->shop->users()->first()));
        $this->assertSame(1, $this->purchases());

        $this->travel(2)->minutes();
        $this->ai = [$this->order(), $this->text('Siap kak, pesanannya sudah diproses ya.')];
        $this->says('Cod');

        $this->assertSame('Siap kak, pesanannya sudah diproses ya.', $this->last());
        $this->assertSame(ClosedOrder::SAME, $this->toolResults()[0]['status']);
        $this->assertSame(0, $this->activities($lead, CodCheck::SENT));
        $this->assertSame(0, $this->recorded($lead));
        $this->assertSame('Dikemas & dikirim', $this->stageOf($lead));
        $this->assertSame(1, $this->purchases());
    }

    public function test_a_waiting_check_no_longer_counts_once_cs_links_a_resi(): void
    {
        $this->switchOn();
        $lead = $this->rincian();
        $this->travel(2)->minutes();
        $this->says('Cod');
        $this->assertIsCheck($this->last());

        $this->travel(5)->minutes();
        $this->linkResi($lead);
        $this->travel(2)->minutes();
        $this->ai = [$this->text('Siap kak 🙏')];
        $this->says('ok');

        $this->assertSame(0, $this->recorded($lead));
        $this->assertSame(1, $this->activities($lead, CodCheck::CANCELLED));
        $this->assertSame(1, $this->activities($lead, CodCheck::SENT));
        $this->assertNull($this->inShop(fn () => CodCheck::pending($lead->fresh())));
        $this->assertSame('Siap kak 🙏', $this->last());
    }

    public function test_the_model_recording_a_closed_order_again_is_told_it_is_recorded_with_the_switch_off_too(): void
    {
        $lead = $this->closedCod();
        $this->travel(5)->minutes();
        $this->ai = [$this->order(), $this->text('Pesanannya sudah tercatat dan diproses kak.')];

        $this->says('Kak pesanan saya Kaos Lari hitam 2 ya, COD');

        $this->assertSame(ClosedOrder::SAME, $this->toolResults()[0]['status']);
        $this->assertSame(ClosedOrder::SAME_RESULT, $this->toolResults()[0]['pesan']);
        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame(1, $this->purchases());
    }

    public function test_a_change_after_the_resi_goes_to_cs_and_changes_nothing(): void
    {
        $lead = $this->closedCod();
        $this->linkResi($lead);
        $this->switchOn();
        $this->travel(5)->minutes();
        $this->ai = [$this->order(['items' => [['product_id' => $this->kaos->id, 'varian' => 'Putih', 'jumlah' => 2]]]), $this->text('Siap kak, warnanya kami ganti putih.')];

        $change = $this->says('Kak warnanya ganti putih ya');

        $this->assertSame(AiDraft::HANDOFF, $this->draftFor($change)->status);
        $this->assertStringContainsString('sudah closing', (string) $this->draftFor($change)->reason);
        $this->assertSame(ClosedOrder::CHANGE, $this->toolResults()[0]['status']);
        $this->assertNotSame('Siap kak, warnanya kami ganti putih.', $this->last());
        $this->assertSame('Hitam', $lead->fresh()->variant);
        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame(0, $this->activities($lead, CodCheck::SENT));
    }

    public function test_a_change_before_the_resi_gets_the_cod_check_and_the_same_transfer_order_is_not_recorded_twice(): void
    {
        $this->switchOn();
        $lead = $this->buyer();
        $this->summary($lead, 'Rincian pesanan kak: Kaos Lari Hitam x2 Rp 178.000 + ongkir JNE REG Rp 62.000 = total Rp 240.000. Pembayaran via transfer ya. Mohon konfirmasinya.');
        $this->says('Sesuai kak');
        $this->assertSame(1, $this->recorded($lead));
        $this->assertSame('Menunggu pembayaran', $this->stageOf($lead));
        $instructions = count($this->sent());

        // The same transfer order again: nothing written, no second payment instruction.
        $this->travel(2)->minutes();
        $this->ai = [$this->order(['pembayaran' => 'transfer']), $this->text('Pesanannya sudah tercatat kak, silakan transfer sesuai total ya.')];
        $this->says('Jadi pesanan saya kaos hitam 2 ya kak');
        $this->assertSame(ClosedOrder::SAME, $this->toolResults()[0]['status']);
        $this->assertSame(1, $this->recorded($lead));
        $this->assertCount($instructions + 1, $this->sent());

        // No parcel and not shipping yet: a change to COD goes through the check as usual.
        $this->travel(2)->minutes();
        $this->ai = [$this->order(['items' => [['product_id' => $this->kaos->id, 'varian' => 'Hitam', 'jumlah' => 3]]])];
        $this->says('Kak jadi 3 ya, bayarnya COD aja');
        $this->assertStringContainsString('*Konfirmasi pesanan*', $this->last());
        $this->assertStringEndsWith(CodCheck::CLOSING, $this->last());
        $this->assertStringContainsString('Kaos Lari (Hitam) x 3', $this->last());
        $this->assertSame(1, $this->recorded($lead));

        $this->says('OK');
        $this->assertSame(2, $this->recorded($lead));
        $this->assertSame('Dikemas & dikirim', $this->stageOf($lead));
    }

    public function test_a_real_second_order_is_still_recorded(): void
    {
        $lead = $this->closedCod();
        $this->linkResi($lead);
        $this->travel(5)->minutes();

        // An extra unit while the first parcel is on its way: a new order.
        $this->ai = [$this->order(['pesanan_baru' => true, 'items' => [['product_id' => $this->kaos->id, 'varian' => 'Putih', 'jumlah' => 1]]]), $this->text('Siap kak, pesanan tambahan Kaos Lari Putih 1 dicatat.')];
        $this->says('Kak saya mau pesan lagi 1 yang putih ya, COD');
        $this->assertSame(2, $this->recorded($lead));

        // The same order word for word while it is still on its way is no new order: CS decides.
        $this->travel(5)->minutes();
        $this->ai = [$this->order(['pesanan_baru' => true, 'items' => [['product_id' => $this->kaos->id, 'varian' => 'Putih', 'jumlah' => 1]]])];
        $again = $this->says('Pesan lagi 1 yang putih ya kak');
        $this->assertSame(AiDraft::HANDOFF, $this->draftFor($again)->status);
        $this->assertSame(2, $this->recorded($lead));

        // After "Selesai" the buyer may order the very same thing again.
        $this->inShop(fn () => $lead->fresh()->forceFill(['stage_id' => Stage::query()->where('name', 'Selesai')->value('id'), 'stage_entered_at' => now()])->save());
        $this->travel(5)->minutes();
        $this->ai = [$this->order(['pesanan_baru' => true]), $this->text('Siap kak, pesanan baru dicatat.')];
        $this->says('Kak mau order lagi kaos hitam 2 COD ya');
        $this->assertSame(3, $this->recorded($lead));
    }

    public function test_the_switch_is_per_agency_off_by_default_and_kept_by_the_settings_form(): void
    {
        $other = app(ProvisionTenant::class)('Toko Lain', 'toko-lain', User::factory()->create(), 'retail');
        $property = app(ProvisionTenant::class)('Agensi Baru', 'agensi-baru', User::factory()->create(), 'properti');

        foreach ([$this->shop, $other, $property] as $tenant) {
            $this->assertFalse(AiSettings::of($tenant->fresh())->codCheck(), $tenant->slug.' starts off');
        }
        $this->assertArrayNotHasKey('cod_check', AiSettings::NEW_PROPERTY);

        // Turned on from Mode AI for this agency only.
        $this->actingInTenant($this->adminOf($this->shop), $this->shop);
        Livewire::test(AiModes::class)->assertSee('Konfirmasi ulang sebelum closing COD')->callAction('codCheck');
        $this->assertTrue(AiSettings::of($this->shop->fresh())->codCheck());
        $this->assertFalse(AiSettings::of($other->fresh())->codCheck());
        $this->assertFalse(CodCheck::applies($other->fresh()));

        // Saving Arahan AI (lanjutan) keeps it.
        $saved = AiSettings::save($this->shop->fresh()->ai_settings, AiSettings::of($this->shop->fresh())->form());
        $this->assertTrue($saved['cod_check']);

        // A property agency is not offered the switch.
        $this->actingInTenant($this->adminOf($property), $property);
        Livewire::test(AiModes::class)->assertDontSee('Konfirmasi ulang sebelum closing COD');
    }
}
