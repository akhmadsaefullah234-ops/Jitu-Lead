<?php

namespace Tests\Feature;

use App\Actions\ProvisionTenant;
use App\Actions\RunFollowUps;
use App\Digital\PaymentProofs;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\LeadForms\FormTemplates;
use App\Mail\DigitalAccessReady;
use App\Mail\DigitalPaymentInstructions;
use App\Mail\DigitalPaymentProofRejected;
use App\Mail\DigitalPaymentReminder;
use App\Mail\PaymentProofReceived;
use App\Models\FollowUpLog;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadForm;
use App\Models\PaymentAccount;
use App\Models\PaymentProof;
use App\Models\PaymentProofLink;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Prompt AK: the transfer proof uploaded on the buyer's signed page /bukti/{token} from the instructions email
 * (App\Digital\PaymentProofs, App\Http\Controllers\Public\PaymentProofController).
 */
class PaymentProofUploadTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT = '7771234567';

    private Tenant $digital;

    private LeadForm $form;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('digital');
        Storage::fake(PaymentProofs::DISK);
        RateLimiter::clear('proof-upload');

        $this->digital = app(ProvisionTenant::class)('Velvet Contoh', 'velvet-contoh', User::factory()->create(), 'digital');
        $this->digital->forceFill(['payment_settings' => ['kode_unik' => true, 'batas_waktu_bayar' => 24],
            'profile' => ['email' => 'halo@velvet.test', 'whatsapp' => '081200001111']])->save();
        Storage::disk('digital')->put($this->digital->id.'/ludo.html', '<html><body data-lic="{{LISENSI}}"></body></html>');
        $this->in(fn () => Property::create(['name' => 'Ludo Pasutri', 'price_from' => 99000, 'access_days' => 30, 'access_max_downloads' => 5,
            'access_file_path' => $this->digital->id.'/ludo.html', 'access_file_name' => 'ludo.html']));
        $this->in(fn () => PaymentAccount::create(['bank_name' => 'BCA', 'account_number' => self::ACCOUNT, 'account_holder' => 'Velvet Contoh', 'active' => true, 'sort_order' => 1]));
        $this->form = $this->in(fn () => LeadForm::create(['name' => 'Beli Ludo', 'slug' => 'beli-ludo', 'status' => 'active', 'is_primary' => false]
            + FormTemplates::attributes(FormTemplates::DIGITAL_PURCHASE)));
        // The Ludo form as the owner set it: name and email, no WhatsApp number.
        $this->form->update(['fields' => array_values(array_filter(array_map(fn ($f) => $f['key'] === 'produk' ? ['options' => ['Ludo Pasutri']] + $f : $f, $this->form->fields),
            fn ($f) => $f['key'] !== 'whatsapp'))]);

        config(['mail.from.address' => 'noreply@jitu.test']);
        Http::fake();
        Mail::fake();
    }

    private function in(callable $fn, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->run($tenant ?? $this->digital, $fn);
    }

    /** The Ludo form as it is now: name and email, no WhatsApp. */
    private function buy(): Lead
    {
        $this->postJson('/f/'.$this->digital->slug.'/'.$this->form->slug, ['f' => [
            'nama' => 'Dina Ayu', 'email' => 'dina@contoh.test', 'produk' => 'Ludo Pasutri', 'perangkat' => 'Android',
        ]])->assertOk();

        return $this->lead();
    }

    private function lead(): Lead
    {
        return $this->in(fn () => Lead::query()->with('stage')->firstOrFail());
    }

    /** The upload address in the instructions email. */
    private function pageUrl(): string
    {
        $url = null;
        Mail::assertSent(DigitalPaymentInstructions::class, function (DigitalPaymentInstructions $mail) use (&$url) {
            $url = $mail->proofUrl;

            return true;
        });
        $this->assertNotNull($url);

        return $url;
    }

    private function image(string $name = 'bukti.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 600, 900);
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('bukti.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
    }

    private function upload(string $url, ?UploadedFile $file, array $extra = [])
    {
        return $this->post($url, array_filter(['bukti' => $file]) + $extra);
    }

    private function proofs(): int
    {
        return PaymentProof::query()->withoutGlobalScopes()->count();
    }

    private function activities(string $type): array
    {
        return $this->in(fn () => LeadActivity::query()->where('type', $type)->orderBy('id')->pluck('body')->all());
    }

    // ---- Emails ----------------------------------------------------------------------------------------------------

    public function test_the_instructions_email_puts_the_upload_button_first_and_whatsapp_after(): void
    {
        $this->buy();

        Mail::assertSent(DigitalPaymentInstructions::class, function (DigitalPaymentInstructions $mail) {
            $html = $mail->render();
            $button = strpos($html, 'Unggah bukti transfer');

            return $button !== false && str_contains($html, '/bukti/') && str_contains($html, 'signature=')
                && strpos($html, 'https://wa.me/6281200001111') > $button && ! str_contains($html, 'membalas chat WhatsApp');
        });

        $link = PaymentProofLink::query()->withoutGlobalScopes()->sole();
        $lead = $this->lead();
        $this->assertSame(40, strlen($link->token));
        $this->assertTrue($link->expires_at->equalTo($lead->payment_due_at->copy()->addDays(3)));
        // The token is never in the activity.
        $this->assertStringNotContainsString($link->token, $this->in(fn () => LeadActivity::query()->pluck('body')->implode("\n")));
    }

    public function test_an_agency_without_a_whatsapp_number_sends_an_email_without_whatsapp(): void
    {
        $this->digital->forceFill(['profile' => ['email' => 'halo@velvet.test']])->save();

        $this->buy();

        Mail::assertSent(DigitalPaymentInstructions::class, function (DigitalPaymentInstructions $mail) {
            $html = $mail->render();

            return str_contains($html, 'Unggah bukti transfer') && ! str_contains($html, 'wa.me') && ! str_contains($html, 'WhatsApp');
        });
    }

    public function test_the_reminder_email_carries_the_upload_button(): void
    {
        $this->buy();
        $this->in(fn () => Lead::query()->update(['stage_entered_at' => now()->subDay()->startOfDay()->addHours(2)]));
        $this->travelTo(now()->setTime(12, 0));

        app(RunFollowUps::class)($this->digital);

        Mail::assertSent(DigitalPaymentReminder::class, fn (DigitalPaymentReminder $mail) => str_contains($mail->render(), 'Unggah bukti transfer')
            && str_contains((string) $mail->proofUrl, '/bukti/') && ! str_contains($mail->render(), self::ACCOUNT));
        // The buyer has no WhatsApp number: the reminder went by email alone.
        $this->assertStringContainsString('pembeli tanpa nomor WhatsApp', (string) $this->in(fn () => FollowUpLog::query()->value('note')));
    }

    // ---- The page --------------------------------------------------------------------------------------------------

    public function test_the_page_shows_the_product_total_and_accounts(): void
    {
        $lead = $this->buy();

        $this->get($this->pageUrl())->assertOk()
            ->assertSee('Unggah bukti transfer')->assertSee('Ludo Pasutri')->assertSee(self::ACCOUNT)
            ->assertSee(number_format((int) $lead->payment_amount, 0, ',', '.'))->assertSee('name="bukti"', false)
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_a_wrong_signature_is_refused(): void
    {
        $this->buy();
        $url = $this->pageUrl();

        $this->get(preg_replace('/signature=[a-f0-9]+/', 'signature='.str_repeat('0', 64), $url))->assertForbidden();
        $this->get(preg_replace('/expires=\d+/', 'expires='.now()->addYear()->timestamp, $url))->assertForbidden();
        $this->upload(preg_replace('/signature=[a-f0-9]+/', 'signature='.str_repeat('0', 64), $url), $this->image())->assertForbidden();

        $token = PaymentProofLink::query()->withoutGlobalScopes()->value('token');
        $this->get('/bukti/'.$token)->assertForbidden();
        $this->assertSame(0, $this->proofs());
    }

    public function test_an_expired_link_shows_a_page_and_takes_nothing(): void
    {
        $this->buy();
        $url = $this->pageUrl();

        $this->travelTo(now()->addDays(5));

        $this->get($url)->assertStatus(410)->assertSee('kedaluwarsa');
        $this->upload($url, $this->image())->assertStatus(410);
        $this->assertSame(0, $this->proofs());
    }

    public function test_an_upload_is_kept_privately_and_flags_the_lead_for_the_admin(): void
    {
        $lead = $this->buy();
        $url = $this->pageUrl();

        $this->upload($url, $this->image(), ['catatan' => 'dari rekening Dina'])->assertStatus(303)->assertRedirectContains('terkirim=1');

        $proof = PaymentProof::query()->withoutGlobalScopes()->sole();
        $this->assertMatchesRegularExpression('#^'.$this->digital->id.'/'.$lead->id.'/[A-Za-z0-9]{40}\.jpg$#', $proof->path);
        Storage::disk(PaymentProofs::DISK)->assertExists($proof->path);
        $this->assertSame('image/jpeg', $proof->mime);
        $this->assertSame('dari rekening Dina', $proof->note);

        $lead = $this->lead();
        $this->assertNotNull($lead->payment_proof_at);
        $this->assertNull($lead->paid_at);
        $this->assertSame('Menunggu pembayaran', $lead->stage->name);
        $this->assertSame(['Bukti transfer masuk lewat halaman unggah, perlu dicek'], $this->activities('payment_proof'));
        $this->assertStringNotContainsString(self::ACCOUNT, $this->in(fn () => LeadActivity::query()->pluck('body')->implode("\n")));

        Mail::assertSent(PaymentProofReceived::class, fn (PaymentProofReceived $mail) => $mail->uploaded && $mail->hasTo($this->adminOf($this->digital)->email)
            && str_contains($mail->render(), 'halaman unggah'));

        // After the send: the message and "sedang diperiksa".
        $this->get($url.'&terkirim=1')->assertOk()->assertSee('Bukti diterima, admin akan mengecek')->assertSee('sedang diperiksa');
    }

    public function test_a_pdf_is_accepted(): void
    {
        $this->buy();

        $this->upload($this->pageUrl(), $this->pdf())->assertStatus(303);

        $this->assertSame('application/pdf', PaymentProof::query()->withoutGlobalScopes()->value('mime'));
    }

    public function test_a_file_too_large_or_of_the_wrong_type_is_refused(): void
    {
        $this->buy();
        $url = $this->pageUrl();

        $this->upload($url, UploadedFile::fake()->image('besar.jpg')->size(5121))->assertStatus(422)->assertSee('maksimal 5 MB');
        $this->upload($url, UploadedFile::fake()->createWithContent('bukti.txt', 'transfer 99.000'))->assertStatus(422)->assertSee('Kirim foto (JPG, PNG, WebP) atau PDF');
        $this->upload($url, UploadedFile::fake()->createWithContent('bukti.gif', base64_decode('R0lGODlhAQABAAAAACw=')))->assertStatus(422);
        $this->upload($url, null)->assertStatus(422)->assertSee('Pilih foto atau PDF');

        $this->assertSame(0, $this->proofs());
        $this->assertNull($this->lead()->payment_proof_at);
    }

    public function test_a_disguised_file_is_refused(): void
    {
        $this->buy();
        $url = $this->pageUrl();

        // A script named as a picture, a picture header with a script behind it, and a "PDF" that is HTML.
        $this->upload($url, UploadedFile::fake()->createWithContent('bukti.jpg', '<?php system($_GET["c"]); ?>'))->assertStatus(422);
        $this->upload($url, UploadedFile::fake()->createWithContent('bukti.jpg', "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00<script>alert(1)</script>"))->assertStatus(422)
            ->assertSee('bukan foto atau PDF');
        $this->upload($url, UploadedFile::fake()->createWithContent('bukti.pdf', '<html><script>alert(1)</script></html>'))->assertStatus(422);

        $this->assertSame(0, $this->proofs());
        $this->assertSame([], Storage::disk(PaymentProofs::DISK)->allFiles());
    }

    public function test_the_buyer_may_upload_again_up_to_three_files(): void
    {
        $this->buy();
        $url = $this->pageUrl();

        $this->upload($url, $this->image())->assertStatus(303);
        $this->upload($url, $this->pdf())->assertStatus(303);
        $this->upload($url, $this->image('lagi.png'))->assertStatus(303);
        $this->upload($url, $this->image())->assertStatus(422)->assertSee('sedang diperiksa admin');

        $this->assertSame(3, $this->proofs());
        // The admin is told once; later files are added to the lead.
        Mail::assertSent(PaymentProofReceived::class, 1);
        $this->assertCount(3, $this->activities('payment_proof'));
        $this->get($url)->assertOk()->assertDontSee('name="bukti"', false);
    }

    public function test_uploads_are_rate_limited_per_link(): void
    {
        $this->buy();
        $url = $this->pageUrl();

        foreach (range(1, 10) as $i) {
            $this->upload($url, UploadedFile::fake()->createWithContent('x.txt', 'x'))->assertStatus(422);
        }

        $this->upload($url, $this->image())->assertStatus(429);
        $this->assertSame(0, $this->proofs());
    }

    public function test_a_bot_filling_the_hidden_field_keeps_nothing(): void
    {
        $this->buy();

        $this->upload($this->pageUrl(), $this->image(), ['website' => 'http://spam.test'])->assertStatus(303);

        $this->assertSame(0, $this->proofs());
        $this->assertNull($this->lead()->payment_proof_at);
    }

    // ---- Admin side ------------------------------------------------------------------------------------------------

    public function test_payment_received_after_an_upload_sends_the_access_and_the_page_says_paid(): void
    {
        $lead = $this->buy();
        $url = $this->pageUrl();
        $this->upload($url, $this->image())->assertStatus(303);

        $this->actingInTenant($this->adminOf($this->digital), $this->digital);
        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])
            ->assertActionVisible('digitalProofRejected')
            ->assertSee('Bukti transfer')
            ->callAction('digitalPaymentReceived');

        $lead = $this->lead();
        $this->assertNotNull($lead->paid_at);
        $this->assertSame('Lunas & akses terkirim', $lead->stage->name);
        Mail::assertSent(DigitalAccessReady::class, 1);

        auth()->logout();
        app(CurrentTenant::class)->set(null);
        $this->get($url)->assertOk()->assertSee('Pembayaran sudah diterima')->assertSee('/akses/', false)->assertDontSee('name="bukti"', false)
            ->assertDontSee(self::ACCOUNT);
        $this->upload($url, $this->image())->assertOk()->assertSee('Pembayaran sudah diterima');
        $this->assertSame(1, $this->proofs());
    }

    public function test_an_upload_never_marks_the_purchase_paid(): void
    {
        $this->buy();

        $this->upload($this->pageUrl(), $this->image())->assertStatus(303);

        $this->assertNull($this->lead()->paid_at);
        Mail::assertNotSent(DigitalAccessReady::class);
    }

    public function test_bukti_belum_sesuai_asks_the_buyer_to_upload_again_on_the_same_page(): void
    {
        $lead = $this->buy();
        $url = $this->pageUrl();
        $this->upload($url, $this->image())->assertStatus(303);

        $this->actingInTenant($this->adminOf($this->digital), $this->digital);
        Livewire::test(EditLead::class, ['record' => $lead->getRouteKey()])->callAction('digitalProofRejected');

        $lead = $this->lead();
        $this->assertNull($lead->payment_proof_at);
        $this->assertNull($lead->paid_at);
        $this->assertNotNull(PaymentProof::query()->withoutGlobalScopes()->value('rejected_at'));
        $this->assertStringContainsString('Bukti transfer belum sesuai', implode("\n", $this->activities('payment_proof_rejected')));

        $again = null;
        Mail::assertSent(DigitalPaymentProofRejected::class, function (DigitalPaymentProofRejected $mail) use (&$again) {
            $again = $mail->proofUrl;

            return $mail->hasTo('dina@contoh.test') && str_contains($mail->render(), 'Unggah ulang bukti transfer');
        });
        $this->assertSame(PaymentProofLink::query()->withoutGlobalScopes()->value('token'), str($again)->after('/bukti/')->before('?')->value());

        // The new upload notifies the admin again.
        auth()->logout();
        app(CurrentTenant::class)->set(null);
        $this->upload($again, $this->image())->assertStatus(303);
        Mail::assertSent(PaymentProofReceived::class, 2);
        $this->assertNotNull($this->lead()->payment_proof_at);
    }

    public function test_the_file_opens_only_for_the_agency_that_owns_it(): void
    {
        $lead = $this->buy();
        $this->upload($this->pageUrl(), $this->image())->assertStatus(303);
        $proof = PaymentProof::query()->withoutGlobalScopes()->sole();

        // Nobody signed in, and another agency's admin, get the same 404.
        $this->get(route('payment.proof.file', $proof->id))->assertNotFound();

        $other = app(ProvisionTenant::class)('Toko Lain', 'toko-lain', User::factory()->create(), 'digital');
        $this->actingAs($this->adminOf($other));
        $this->get(route('payment.proof.file', $proof->id))->assertNotFound();
        $this->in(fn () => $this->assertSame(0, PaymentProof::query()->count()), $other);

        $this->actingAs($this->adminOf($this->digital));
        $this->get(route('payment.proof.file', $proof->id))->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($lead->id, (int) $proof->lead_id);
    }

    public function test_a_shop_gets_no_upload_page(): void
    {
        $shop = $this->makeTenant('toko-baju');
        $lead = $this->makeLead($shop, ['email' => 'b@contoh.test']);

        $this->assertNull(app(PaymentProofs::class)->urlFor($lead));
        $this->assertSame(0, PaymentProofLink::query()->withoutGlobalScopes()->count());
    }
}
