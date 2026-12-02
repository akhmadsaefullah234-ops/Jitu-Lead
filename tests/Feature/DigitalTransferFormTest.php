<?php

namespace Tests\Feature;

use App\Actions\ProvisionTenant;
use App\Actions\RecordPurchase;
use App\Actions\RunFollowUps;
use App\Ai\DigitalTools;
use App\Automation\DigitalStageAutomation;
use App\Automation\DigitalStages;
use App\Enums\AiMode;
use App\Enums\WaChannelStatus;
use App\Enums\WaChannelType;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\LeadForms\FormTemplates;
use App\Mail\DigitalAccessReady;
use App\Mail\DigitalPaymentInstructions;
use App\Mail\DigitalPaymentReminder;
use App\Models\DigitalAccess;
use App\Models\FollowUpLog;
use App\Models\FollowUpRule;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadForm;
use App\Models\PaymentAccount;
use App\Models\PaymentGateway;
use App\Models\Property;
use App\Models\Stage;
use App\Models\Tenant;
use App\Models\TrackingSetting;
use App\Models\User;
use App\Models\WaChannel;
use App\Models\WaMessage;
use App\Support\CurrentTenant;
use App\WhatsApp\GatewayUrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Prompt AI: a digital product paid by manual transfer, from the "Pembelian produk digital" form to the access sent
 * (App\Digital\FormPurchase, App\Payments\PaymentInstructions, App\Automation\DigitalStageAutomation::paymentReceived).
 */
class DigitalTransferFormTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT = '7771234567';

    private Tenant $digital;

    private Property $ludo;

    private LeadForm $form;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('digital');
        $this->digital = app(ProvisionTenant::class)('Velvet Contoh', 'velvet-contoh', User::factory()->create(), 'digital');
        $this->digital->forceFill(['payment_settings' => ['kode_unik' => true, 'batas_waktu_bayar' => 24],
            'profile' => ['email' => 'halo@velvet.test', 'whatsapp' => '081200001111']])->save();
        Storage::disk('digital')->put($this->digital->id.'/ludo.html', '<html><body data-lic="{{LISENSI}}"></body></html>');
        $this->ludo = $this->in(fn () => Property::create(['name' => 'Ludo Pasutri', 'price_from' => 99000, 'access_days' => 30, 'access_max_downloads' => 5,
            'access_file_path' => $this->digital->id.'/ludo.html', 'access_file_name' => 'ludo.html']));
        $this->in(fn () => PaymentAccount::create(['bank_name' => 'BCA', 'account_number' => self::ACCOUNT, 'account_holder' => 'Velvet Contoh', 'active' => true, 'sort_order' => 1]));
        $this->form = $this->in(fn () => LeadForm::create(['name' => 'Beli Ludo', 'slug' => 'beli-ludo', 'status' => 'active', 'is_primary' => false]
            + FormTemplates::attributes(FormTemplates::DIGITAL_PURCHASE)));
        $this->form->update(['fields' => array_map(fn ($f) => $f['key'] === 'produk' ? ['options' => ['Ludo Pasutri']] + $f : $f, $this->form->fields)]);

        config(['services.anthropic.key' => 'test-key', 'whatsapp.allow_private_gateway_hosts' => false, 'mail.from.address' => 'noreply@jitu.test']);
        GatewayUrlGuard::resolveUsing(fn (string $host) => $host === 'gw.example.com' ? ['93.184.216.34'] : []);
        Http::fake([
            'api.anthropic.com/*' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Baik, Kak.']]]),
            'gw.example.com/*' => fn () => Http::response(['id' => 'g'.++$this->n]),
            'graph.facebook.com/*' => Http::response(['events_received' => 1]),
        ]);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        GatewayUrlGuard::resolveUsing(null);
        parent::tearDown();
    }

    private function in(callable $fn, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->run($tenant ?? $this->digital, $fn);
    }

    private function channel(): WaChannel
    {
        return $this->in(fn () => WaChannel::query()->first() ?? WaChannel::create([
            'type' => WaChannelType::Gateway, 'name' => 'GW', 'phone' => '+628990000002',
            'status' => WaChannelStatus::Connected, 'position' => 1, 'ai_mode' => AiMode::Off,
            'credentials' => ['base_url' => 'https://gw.example.com', 'api_key' => 'k', 'signing_secret' => 's'],
        ]));
    }

    private function submit(array $answers = [], ?LeadForm $form = null): void
    {
        $form ??= $this->form;
        $this->postJson('/f/'.$this->digital->slug.'/'.$form->slug, ['f' => $answers + [
            'nama' => 'Dina Ayu', 'whatsapp' => '089900001234', 'email' => 'dina@contoh.test', 'produk' => 'Ludo Pasutri', 'perangkat' => 'Android',
        ]])->assertOk();
    }

    private function lead(): Lead
    {
        return $this->in(fn () => Lead::query()->with('stage')->firstOrFail());
    }

    private function digitalStage(string $key): Stage
    {
        return $this->in(fn () => (new DigitalStages)->stage($key));
    }

    private function sent(): array
    {
        return $this->in(fn () => WaMessage::query()->where('direction', 'out')->pluck('body')->all());
    }

    /** The transfer instructions sent on WhatsApp (a returning buyer may also get the form's welcome). */
    private function instructions(): array
    {
        return array_values(array_filter($this->sent(), fn ($body) => str_contains((string) $body, 'Total transfer')));
    }

    private function activities(string $type): array
    {
        return $this->in(fn () => LeadActivity::query()->where('type', $type)->orderBy('id')->pluck('body')->all());
    }

    private function allActivityText(): string
    {
        return $this->in(fn () => LeadActivity::query()->pluck('body')->implode("\n"));
    }

    private function confirm(Lead $lead): void
    {
        $this->actingInTenant($this->adminOf($this->digital), $this->digital);
        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])->callAction('digitalPaymentReceived');
    }

    // ---- Form -> purchase -> instructions -----------------------------------------------------------------------

    public function test_the_template_asks_for_the_email(): void
    {
        $email = collect($this->form->fields)->firstWhere('key', 'email');
        $this->assertTrue($email['required']);
    }

    public function test_the_form_records_the_purchase_and_sends_the_instructions_by_email_and_whatsapp(): void
    {
        $this->channel();

        $this->submit();

        $lead = $this->lead();
        $this->assertSame('Menunggu pembayaran', $lead->stage->name);
        $this->assertSame(99000, (int) $lead->deal_value);
        $this->assertSame('transfer', $lead->payment_type);
        $this->assertSame(99000 + (int) $lead->payment_unique_code, (int) $lead->payment_amount);
        $this->assertNotNull($lead->payment_instruction_sent_at);
        $this->assertSame([['product_id' => $this->ludo->id, 'name' => 'Ludo Pasutri', 'variant' => null, 'quantity' => 1, 'price' => 99000]], $lead->order_items);

        // WhatsApp: product, amount with the unique code, account, deadline, how to send the proof.
        $text = (string) collect($this->sent())->last();
        $this->assertStringContainsString('Ludo Pasutri', $text);
        $this->assertStringContainsString(number_format((int) $lead->payment_amount, 0, ',', '.'), $text);
        $this->assertStringContainsString(self::ACCOUNT, $text);
        $this->assertStringContainsString('Mohon transfer sebelum', $text);
        $this->assertStringContainsString('balas chat ini dengan foto bukti transfer', $text);
        $this->assertStringNotContainsString('dikemas', $text);

        Mail::assertSent(DigitalPaymentInstructions::class, function (DigitalPaymentInstructions $mail) use ($lead) {
            $html = $mail->render();

            return $mail->hasTo('dina@contoh.test') && $mail->hasFrom('noreply@jitu.test', 'Velvet Contoh') && $mail->hasReplyTo('halo@velvet.test')
                && str_contains($html, 'Ludo Pasutri') && str_contains($html, self::ACCOUNT) && str_contains($html, (string) $lead->payment_unique_code)
                && str_contains($html, 'https://wa.me/6281200001111') && str_contains($mail->envelope()->subject, 'Instruksi pembayaran Ludo Pasutri');
        });

        // The account number is only in the email and the message: never in the activity.
        $this->assertStringContainsString('dikirim sistem ke email pembeli dan WhatsApp', implode("\n", $this->activities('payment_instruction')));
        $this->assertStringNotContainsString(self::ACCOUNT, $this->allActivityText());
        $this->assertTrue($this->in(fn () => LeadActivity::query()->where('type', 'purchase_recorded')->where('body', 'like', '%oleh formulir%')->exists()));
    }

    public function test_without_a_whatsapp_number_the_email_still_goes_and_the_reason_is_written(): void
    {
        $this->submit();

        $lead = $this->lead();
        $this->assertSame('Menunggu pembayaran', $lead->stage->name);
        $this->assertNotNull($lead->payment_instruction_sent_at);
        $this->assertSame([], $this->sent());
        Mail::assertSent(DigitalPaymentInstructions::class, 1);
        $this->assertStringContainsString('WhatsApp tidak tersedia', implode("\n", $this->activities('payment_instruction')));
    }

    public function test_the_same_buyer_sending_again_gets_no_second_purchase_or_instruction(): void
    {
        $this->channel();
        $this->submit();
        $code = $this->lead()->payment_unique_code;

        $this->submit();

        $this->assertCount(1, $this->activities('purchase_recorded'));
        $this->assertCount(1, $this->activities('payment_instruction'));
        $this->assertCount(1, $this->instructions());
        Mail::assertSent(DigitalPaymentInstructions::class, 1);
        $this->assertSame($code, $this->lead()->payment_unique_code);
        $this->assertStringContainsString('dikirim lagi oleh pembeli yang sama', $this->allActivityText());
    }

    public function test_the_ai_confirming_the_same_purchase_after_the_form_sends_no_second_instruction(): void
    {
        $this->channel();
        $this->submit();
        $lead = $this->lead();

        $result = $this->in(fn () => DigitalTools::for($this->digital, $lead)->run(DigitalTools::RECORD, ['items' => [['product_id' => $this->ludo->id]], 'status' => DigitalTools::CONFIRMED]));
        $this->assertSame(DigitalTools::ALREADY_SENT_NOTE, $result['pesan']);

        $outcome = $this->in(fn () => app(RecordPurchase::class)($lead->refresh(), ['items' => [['product_id' => $this->ludo->id]], 'status' => DigitalTools::CONFIRMED], $this->adminOf($this->digital), 'AI'));
        $this->assertSame('sudah_dikirim', $outcome['instruksi_bayar']);
        $this->assertCount(1, $this->instructions());
        $this->assertCount(1, $this->activities('payment_instruction'));
    }

    public function test_without_an_active_account_nothing_is_sent_and_the_lead_is_flagged(): void
    {
        $this->in(fn () => PaymentAccount::query()->update(['active' => false]));

        $this->submit();

        $lead = $this->lead();
        $this->assertSame('Lead baru', $lead->stage->name);
        $this->assertNull($lead->payment_amount);
        Mail::assertNotSent(DigitalPaymentInstructions::class);
        $this->assertStringContainsString('belum ada rekening aktif', implode("\n", $this->activities('purchase_needs_admin')));
        $this->assertSame([], $this->activities('purchase_recorded'));
    }

    public function test_a_product_without_an_access_file_or_price_is_flagged_not_sold(): void
    {
        $this->in(fn () => $this->ludo->forceFill(['access_file_path' => null, 'access_file_name' => null, 'access_url' => null])->save());
        $this->submit();
        $this->assertStringContainsString('belum punya berkas atau tautan akses', implode("\n", $this->activities('purchase_needs_admin')));

        $this->in(fn () => Lead::query()->delete());
        $this->in(fn () => $this->ludo->forceFill(['access_url' => 'https://contoh.test/ludo', 'price_from' => null])->save());
        $this->submit(['whatsapp' => '089900005555']);
        $this->assertStringContainsString('belum punya harga', implode("\n", $this->activities('purchase_needs_admin')));

        Mail::assertNotSent(DigitalPaymentInstructions::class);
        $this->assertSame([], $this->activities('purchase_recorded'));
    }

    // ---- "Pembayaran diterima" -> access ------------------------------------------------------------------------

    public function test_payment_received_sends_the_access_by_email_and_whatsapp_once_and_purchase_once(): void
    {
        $this->channel();
        $this->in(fn () => TrackingSetting::create(['meta_pixel_id' => '1234567890', 'credentials' => ['meta_capi_token' => 'meta-secret'],
            'pipeline_events' => ['enabled' => true, 'stages' => [$this->digitalStage(DigitalStages::PAID)->id => 'Purchase']]]));
        $this->submit();
        $lead = $this->lead();

        $this->confirm($lead);

        $lead = $this->lead();
        $this->assertSame('Lunas & akses terkirim', $lead->stage->name);
        $this->assertNotNull($lead->paid_at);
        $access = $this->in(fn () => DigitalAccess::query()->where('lead_id', $lead->id)->sole());
        $this->assertSame(5, (int) $access->max_downloads);
        $this->assertTrue($access->expires_at->between(now()->addDays(29), now()->addDays(31)));
        $this->assertStringContainsString('/akses/'.$access->token, (string) collect($this->sent())->last());
        Mail::assertSent(DigitalAccessReady::class, fn (DigitalAccessReady $mail) => $mail->hasTo('dina@contoh.test') && $mail->hasReplyTo('halo@velvet.test')
            && str_contains($mail->render(), '/akses/'.$access->token) && str_contains($mail->render(), 'untuk 5 kali unduh') && str_contains($mail->render(), 'kami kirim tautan baru (maksimal 3 kali)'));
        $this->assertCount(2, $this->activities('access_sent'));

        // Pressed again (a second admin, a double click): nothing new.
        $count = count($this->sent());
        $note = $this->in(fn () => app(DigitalStageAutomation::class)->paymentReceived($this->lead(), $this->adminOf($this->digital)));
        $this->assertStringContainsString('sudah dicatat diterima sebelumnya', $note);
        $this->assertCount($count, $this->sent());
        Mail::assertSent(DigitalAccessReady::class, 1);
        $this->assertSame(1, $this->in(fn () => DigitalAccess::query()->count()));

        $purchases = Http::recorded(fn (Request $r) => str_contains($r->url(), 'graph.facebook.com') && str_contains($r->body(), '"Purchase"'));
        $this->assertCount(1, $purchases);
    }

    public function test_payment_received_without_whatsapp_still_emails_and_writes_why(): void
    {
        $this->submit();

        $this->confirm($this->lead());

        Mail::assertSent(DigitalAccessReady::class, 1);
        $this->assertStringContainsString('WhatsApp tidak tersedia', implode("\n", $this->activities('access_not_sent')));
        $this->assertStringContainsString('dikirim ke email pembeli', implode("\n", $this->activities('access_sent')));
    }

    public function test_payment_received_without_an_email_sends_only_whatsapp(): void
    {
        $this->channel();
        $lead = $this->in(fn () => Lead::create(['name' => 'Budi', 'phone' => '089900002222', 'stage_id' => $this->digitalStage(DigitalStages::PAYMENT)->id, 'property_id' => $this->ludo->id]));

        $this->confirm($lead);

        Mail::assertNotSent(DigitalAccessReady::class);
        $this->assertStringContainsString('/akses/', (string) collect($this->sent())->last());
    }

    // ---- Reminder ------------------------------------------------------------------------------------------------

    public function test_the_payment_reminder_starts_on_and_goes_by_email_and_whatsapp_while_the_greeting_stays_off(): void
    {
        $rules = $this->in(fn () => FollowUpRule::query()->pluck('active', 'name')->all());
        $this->assertTrue($rules['Pengingat bayar H+1']);
        $this->assertFalse($rules['Sapaan H+1']);

        $this->channel();
        $this->submit();
        $this->in(fn () => Lead::query()->update(['stage_entered_at' => now()->subDay()->startOfDay()->addHours(2)]));
        $this->travelTo(now()->setTime(12, 0));

        app(RunFollowUps::class)($this->digital);

        Mail::assertSent(DigitalPaymentReminder::class, fn ($mail) => $mail->hasTo('dina@contoh.test') && ! str_contains($mail->render(), self::ACCOUNT));
        $this->assertStringContainsString('masih menunggu pembayaran', (string) collect($this->sent())->last());
        $this->assertSame('sent', $this->in(fn () => FollowUpLog::query()->value('status')));
    }

    public function test_the_payment_reminder_goes_by_email_alone_without_whatsapp(): void
    {
        $this->submit();
        $this->in(fn () => Lead::query()->update(['stage_entered_at' => now()->subDay()->startOfDay()->addHours(2)]));
        $this->travelTo(now()->setTime(12, 0));

        app(RunFollowUps::class)($this->digital);

        Mail::assertSent(DigitalPaymentReminder::class, 1);
        $this->assertStringContainsString('WhatsApp tidak tersedia', (string) $this->in(fn () => FollowUpLog::query()->value('note')));
    }

    // ---- Other flows unchanged -------------------------------------------------------------------------------------

    public function test_with_ipaymu_on_the_form_does_not_use_the_transfer_flow(): void
    {
        $this->in(fn () => PaymentGateway::create(['va' => '0000001234567890', 'api_key' => 'SANDBOX-KEY', 'sandbox' => true, 'active' => true, 'invoice_hours' => 24, 'access_days' => 7]));

        $this->submit();

        $this->assertSame('Lead baru', $this->lead()->stage->name);
        $this->assertSame([], $this->activities('purchase_recorded'));
        $this->assertSame([], $this->activities('purchase_needs_admin'));
        Mail::assertNotSent(DigitalPaymentInstructions::class);
    }

    public function test_another_digital_form_template_is_unchanged(): void
    {
        $form = $this->in(fn () => FormTemplates::createOrderForm('Ludo Pasutri', [], FormTemplates::ORDER_DIGITAL));

        $this->postJson('/f/'.$this->digital->slug.'/'.$form->slug, ['f' => ['nama' => 'Dina', 'whatsapp' => '089900001234', 'perangkat' => 'Android', 'pembayaran' => 'Transfer bank']])->assertOk();

        $this->assertSame([], $this->activities('purchase_recorded'));
        Mail::assertNotSent(DigitalPaymentInstructions::class);
    }

    public function test_a_shop_and_a_property_agency_are_untouched(): void
    {
        foreach (['retail' => 'Toko Contoh', 'properti' => 'Agensi Contoh'] as $industry => $name) {
            $tenant = app(ProvisionTenant::class)($name, $industry.'-contoh', User::factory()->create(), $industry);
            $form = $this->in(fn () => LeadForm::create(['name' => 'Form', 'slug' => 'form-'.$industry, 'status' => 'active', 'is_primary' => false]
                + FormTemplates::attributes(FormTemplates::BLANK)), $tenant);
            $this->in(fn () => $form->forceFill(['template' => FormTemplates::DIGITAL_PURCHASE])->save(), $tenant);

            $this->postJson('/f/'.$tenant->slug.'/'.$form->slug, ['f' => ['nama' => 'Rani', 'whatsapp' => '089900007777']])->assertOk();

            $this->assertFalse($this->in(fn () => LeadActivity::query()->whereIn('type', ['purchase_recorded', 'purchase_needs_admin', 'payment_instruction'])->exists(), $tenant));
            $this->assertNull($this->in(fn () => Lead::query()->value('payment_amount'), $tenant));
            $this->assertFalse((bool) $this->in(fn () => FollowUpRule::query()->where('active', true)->exists(), $tenant), $industry.' follow-ups stay off');
        }

        Mail::assertNotSent(DigitalPaymentInstructions::class);
    }
}
