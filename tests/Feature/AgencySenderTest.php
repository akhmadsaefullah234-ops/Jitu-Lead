<?php

namespace Tests\Feature;

use App\Actions\ProvisionTenant;
use App\Filament\Admin\Resources\Tenants\Pages\ListTenants;
use App\Mail\AgencyMailer;
use App\Mail\AgencySenderAdmin;
use App\Mail\AgencySenderCheck;
use App\Mail\AgencySenderRefused;
use App\Mail\AgencySenders;
use App\Mail\Concerns\FromAgency;
use App\Mail\Contracts\ForAgencyBuyer;
use App\Mail\DigitalAccessReady;
use App\Mail\DigitalPaymentInstructions;
use App\Mail\DigitalPaymentReminder;
use App\Mail\PaymentProofReceived;
use App\Models\AgencySender;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Tests\TestCase;

/** Prompt AJ: email pengirim per agensi (App\Mail\AgencySenders, AgencyMailer, AgencySenderAdmin). */
class AgencySenderTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $velvet;

    private Tenant $quickers;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.from.address' => 'noreply@jitulead.com', 'mail.from.name' => 'JITU LEAD', 'mail.agency_domain' => 'jitulead.com',
            'store.base_domain' => 'jitulead.com', 'jitu.support_email' => 'pengelola@jitulead.com']);
        $this->velvet = app(ProvisionTenant::class)('Velvet Night', 'velvet-night', User::factory()->create(), 'digital');
        $this->velvet->forceFill(['profile' => ['email' => 'dukungan@velvet.test']])->save();
        $this->quickers = app(ProvisionTenant::class)('Quickers', 'quickers', User::factory()->create(), 'retail');
    }

    private function sender(Tenant $tenant, string $address, bool $verified = true, array $extra = []): AgencySender
    {
        $sender = (new AgencySender)->forceFill(['tenant_id' => $tenant->getKey(), 'name' => $tenant->name, 'address' => $address,
            'domain' => AgencySenders::domainOf($address), 'verified' => $verified] + $extra);
        $sender->save();

        return $sender;
    }

    private function lead(Tenant $tenant, string $email = 'dina@contoh.test'): Lead
    {
        return app(CurrentTenant::class)->run($tenant, fn () => Lead::create(['name' => 'Dina', 'phone' => '+6289900001234', 'email' => $email,
            'stage_id' => $tenant->stages()->first()->getKey()]));
    }

    private function instructions(Tenant $tenant, Lead $lead): DigitalPaymentInstructions
    {
        return new DigitalPaymentInstructions($tenant, $lead, 'Ludo Pasutri', 99123, 123, null, ['BCA 7771234567 a.n. Velvet']);
    }

    /** @return array{0: ?string, 1: ?string, 2: list<string>} from address, from name, reply-to addresses */
    private function sentFrom(Mailable $mail): array
    {
        $envelope = $mail->envelope();

        return [$envelope->from?->address, $envelope->from?->name, array_map(fn ($a) => $a->address, $envelope->replyTo)];
    }

    /** A mail service that refuses any sender on a jitulead.com subdomain, the way Resend refuses an unverified domain. */
    private function refusingMailer(): RefusingTransport
    {
        $transport = new RefusingTransport;
        Mail::extend('refusing', fn () => $transport);
        config(['mail.mailers.refusing' => ['transport' => 'refusing'], 'mail.default' => 'refusing']);
        Mail::purge('refusing');

        return $transport;
    }

    public function test_the_address_must_be_on_the_agencys_own_subdomain_or_a_verified_domain(): void
    {
        $ok = fn (string $address, bool $verified = false, ?Tenant $t = null) => AgencySenders::problem($t ?? $this->velvet, $address, $verified);

        $this->assertNull($ok('halo@velvetnight.jitulead.com'));
        $this->assertNull($ok('Halo@VelvetNight.JituLead.com '), 'case and spaces do not matter');
        $this->assertNotNull($ok('halo@jitulead.com'), 'never the platform domain itself');
        $this->assertNotNull($ok('halo@admin.jitulead.com'), 'never a system subdomain');
        $this->assertNotNull($ok('halo@mail.jitulead.com'));
        $this->assertNotNull($ok('halo@a.b.jitulead.com'), 'one label only');
        $this->assertNotNull($ok('halo@-velvet.jitulead.com'));
        $this->assertNotNull($ok('bukan email'));
        $this->assertNotNull($ok('halo@velvet.id'), 'another domain needs the verified mark');
        $this->assertNull($ok('halo@velvet.id', true));
        $this->assertNotNull($ok('halo@localhost', true));
    }

    public function test_a_domain_belongs_to_one_agency_and_a_store_subdomain_to_its_own_agency(): void
    {
        $this->sender($this->velvet, 'halo@velvetnight.jitulead.com');
        $this->assertNotNull(AgencySenders::problem($this->quickers, 'pesanan@velvetnight.jitulead.com', true), 'the same subdomain twice');
        $this->assertNull(AgencySenders::problem($this->velvet, 'info@velvetnight.jitulead.com', true), 'the agency may change its own address');

        (new Store)->forceFill(['tenant_id' => $this->quickers->getKey(), 'subdomain' => 'quicker', 'domain' => 'quicker.id'])->save();
        $this->assertNotNull(AgencySenders::problem($this->velvet, 'halo@quicker.jitulead.com', true), "another agency's store subdomain");
        $this->assertNotNull(AgencySenders::problem($this->velvet, 'halo@quicker.id', true), "another agency's store domain");
        $this->assertNull(AgencySenders::problem($this->quickers, 'pesanan@quicker.jitulead.com', true));
    }

    public function test_buyer_emails_use_the_agency_sender_only_while_it_is_marked_verified(): void
    {
        $lead = $this->lead($this->velvet);
        $this->assertSame(['noreply@jitulead.com', 'Velvet Night', ['dukungan@velvet.test']], $this->sentFrom($this->instructions($this->velvet, $lead)), 'no sender: as before');

        $sender = $this->sender($this->velvet, 'halo@velvetnight.jitulead.com', false);
        $this->assertNull(AgencySenders::active($this->velvet));
        $this->assertSame('noreply@jitulead.com', $this->sentFrom($this->instructions($this->velvet, $lead))[0], 'not verified yet: platform sender');

        $sender->forceFill(['verified' => true, 'name' => 'Velvet Night Official'])->save();
        $this->assertSame(['halo@velvetnight.jitulead.com', 'Velvet Night Official', ['dukungan@velvet.test']], $this->sentFrom($this->instructions($this->velvet, $lead)));
        $this->assertSame('halo@velvetnight.jitulead.com', $this->sentFrom(new DigitalPaymentReminder($this->velvet, $lead, 'Halo'))[0]);
        $this->assertSame('halo@velvetnight.jitulead.com', $this->sentFrom(new DigitalAccessReady($this->velvet, $lead, 'https://x.test/a', 30, 5))[0]);
        $this->assertSame('halo@velvetnight.jitulead.com', $this->sentFrom(new DigitalAccessReady($this->velvet, $lead, 'https://x.test/a', 30))[0], 'the iPaymu access email too');

        $sender->forceFill(['reply_to' => 'cs@velvet.test'])->save();
        $this->assertSame(['cs@velvet.test'], $this->sentFrom($this->instructions($this->velvet, $lead))[2]);

        $sender->forceFill(['verified' => false])->save();
        $this->assertSame([null, null, []], $this->sentFrom(new DigitalAccessReady($this->velvet, $lead, 'https://x.test/a', 30)), 'the iPaymu email is as it was');
    }

    public function test_a_stored_sender_that_no_longer_passes_the_rules_is_not_used(): void
    {
        $this->sender($this->velvet, 'halo@jitulead.com');
        $this->assertNull(AgencySenders::active($this->velvet));
        $this->assertSame('noreply@jitulead.com', $this->sentFrom($this->instructions($this->velvet, $this->lead($this->velvet)))[0]);
    }

    public function test_one_agencys_sender_never_reaches_another_agencys_emails(): void
    {
        $this->sender($this->velvet, 'halo@velvetnight.jitulead.com');
        $lead = $this->lead($this->quickers);

        $this->assertSame(['noreply@jitulead.com', 'Quickers'], array_slice($this->sentFrom($this->instructions($this->quickers, $lead)), 0, 2));
    }

    public function test_platform_emails_do_not_change(): void
    {
        $this->sender($this->velvet, 'halo@velvetnight.jitulead.com');
        $lead = $this->lead($this->velvet);

        $this->assertNull((new PaymentProofReceived($this->velvet, $lead))->envelope()->from, 'a notice to the agency team keeps the platform sender');
        $this->assertFalse(is_a(PaymentProofReceived::class, ForAgencyBuyer::class, true));

        // Every buyer email goes through AgencyMailer (no direct Mail::to($lead->email)), and every ForAgencyBuyer uses FromAgency.
        foreach (glob(app_path('{*,*/*,*/*/*}.php'), GLOB_BRACE) as $file) {
            $this->assertDoesNotMatchRegularExpression('/Mail::to\(\$lead->email\)/', (string) file_get_contents($file), $file);
        }

        foreach (glob(app_path('Mail/*.php')) as $file) {
            $class = 'App\\Mail\\'.basename($file, '.php');

            if (is_a($class, ForAgencyBuyer::class, true)) {
                $this->assertContains(FromAgency::class, class_uses($class), $class);
            }
        }
    }

    public function test_a_refused_agency_sender_is_retried_once_from_the_platform_written_down_and_told_once_a_day(): void
    {
        $transport = $this->refusingMailer();
        $this->sender($this->velvet, 'halo@velvetnight.jitulead.com');
        $lead = $this->lead($this->velvet);
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logs) {
            $logs[] = $e->message.' '.json_encode($e->context);
        });

        app(CurrentTenant::class)->run($this->velvet, fn () => AgencyMailer::send($lead->email, $this->instructions($this->velvet, $lead), $lead));

        $this->assertSame(['halo@velvetnight.jitulead.com'], $transport->refused);
        $buyer = collect($transport->sent)->firstWhere('to', 'dina@contoh.test');
        $this->assertSame('noreply@jitulead.com', $buyer['from'], 'the retry goes from the platform sender');
        $this->assertSame('Velvet Night', $buyer['name']);
        $this->assertCount(1, collect($transport->sent)->where('to', 'pengelola@jitulead.com'), 'the owner is told');

        $activity = app(CurrentTenant::class)->run($this->velvet, fn () => LeadActivity::query()->where('type', 'email_platform_sender')->sole());
        $this->assertStringStartsWith('Email dikirim dari pengirim platform karena pengirim agensi halo@velvetnight.jitulead.com ditolak layanan email (kode 550)', $activity->body);
        $this->assertStringNotContainsString('dina@', $activity->body);

        $this->assertNotEmpty($logs);
        foreach ($logs as $line) {
            $this->assertStringNotContainsString('dina@contoh.test', $line, 'no recipient in the log');
            $this->assertStringNotContainsString('7771234567', $line, 'no content in the log');
        }

        app(CurrentTenant::class)->run($this->velvet, fn () => AgencyMailer::send($lead->email, $this->instructions($this->velvet, $lead), $lead));
        $this->assertCount(2, collect($transport->sent)->where('to', 'dina@contoh.test'));
        $this->assertCount(1, collect($transport->sent)->where('to', 'pengelola@jitulead.com'), 'once per agency per day');

        $this->travel(1)->days();
        app(CurrentTenant::class)->run($this->velvet, fn () => AgencyMailer::send($lead->email, $this->instructions($this->velvet, $lead), $lead));
        $this->assertCount(2, collect($transport->sent)->where('to', 'pengelola@jitulead.com'), 'again the next day');
    }

    public function test_an_accepted_agency_sender_sends_once_with_no_retry_or_alert(): void
    {
        $transport = $this->refusingMailer();
        $transport->refuse = false;
        $this->sender($this->velvet, 'halo@velvetnight.jitulead.com');
        $lead = $this->lead($this->velvet);

        app(CurrentTenant::class)->run($this->velvet, fn () => AgencyMailer::send($lead->email, $this->instructions($this->velvet, $lead), $lead));

        $this->assertSame([['to' => 'dina@contoh.test', 'from' => 'halo@velvetnight.jitulead.com', 'name' => 'Velvet Night']], $transport->sent);
        $this->assertSame(0, app(CurrentTenant::class)->run($this->velvet, fn () => LeadActivity::query()->where('type', 'email_platform_sender')->count()));
    }

    public function test_without_an_agency_sender_a_refusal_is_not_retried(): void
    {
        $transport = $this->refusingMailer();
        $transport->refuseAll = true;
        $lead = $this->lead($this->velvet);

        $this->expectException(TransportException::class);

        try {
            AgencyMailer::send($lead->email, $this->instructions($this->velvet, $lead), $lead);
        } finally {
            $this->assertCount(1, $transport->refused);
        }
    }

    public function test_the_payment_instructions_go_out_from_the_agency_sender_end_to_end(): void
    {
        Mail::fake();
        $this->sender($this->velvet, 'halo@velvetnight.jitulead.com');
        $lead = $this->lead($this->velvet);

        app(CurrentTenant::class)->run($this->velvet, fn () => AgencyMailer::send($lead->email, $this->instructions($this->velvet, $lead), $lead));

        Mail::assertSent(DigitalPaymentInstructions::class, fn (DigitalPaymentInstructions $m) => $m->hasTo('dina@contoh.test') && $m->hasFrom('halo@velvetnight.jitulead.com', 'Velvet Night'));
    }

    private function asOwner(): User
    {
        $owner = User::factory()->create(['email' => 'pemilik@jitulead.com']);
        $owner->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $owner;
    }

    public function test_the_platform_owner_sets_the_sender_with_its_rules(): void
    {
        $this->asOwner();
        $this->sender($this->quickers, 'pesanan@quicker.jitulead.com');
        $form = fn (array $data) => $data + ['name' => 'Velvet Night', 'address' => 'halo@velvetnight.jitulead.com', 'reply_to' => '', 'verified' => false];

        foreach (['halo@jitulead.com', 'halo@admin.jitulead.com', 'halo@quicker.jitulead.com', 'halo@velvet.id'] as $bad) {
            Livewire::test(ListTenants::class)->callAction(TestAction::make('sender')->table($this->velvet), $form(['address' => $bad]))
                ->assertHasActionErrors(['address']);
        }
        $this->assertNull(AgencySenders::of($this->velvet));

        Livewire::test(ListTenants::class)->callAction(TestAction::make('sender')->table($this->velvet), $form([]))->assertHasNoActionErrors();
        $sender = AgencySenders::of($this->velvet);
        $this->assertSame(['halo@velvetnight.jitulead.com', 'velvetnight.jitulead.com', false], [$sender->address, $sender->domain, $sender->verified]);
        $this->assertNull(AgencySenders::active($this->velvet), 'saved but not used until verified');

        Livewire::test(ListTenants::class)->callAction(TestAction::make('sender')->table($this->velvet), $form(['address' => 'Halo@Velvet.ID', 'verified' => true, 'reply_to' => 'cs@velvet.test']))
            ->assertHasNoActionErrors();
        $this->assertSame(['halo@velvet.id', 'cs@velvet.test'], [AgencySenders::active($this->velvet)?->address, AgencySenders::active($this->velvet)?->reply_to]);
        $this->assertSame(1, AgencySender::query()->where('tenant_id', $this->velvet->getKey())->count(), 'one sender per agency');
    }

    public function test_the_form_starts_from_the_store_subdomain_and_the_agency_email(): void
    {
        $this->asOwner();
        Livewire::test(ListTenants::class)->mountAction(TestAction::make('sender')->table($this->velvet))
            ->assertActionDataSet(['name' => 'Velvet Night', 'address' => 'pesanan@velvet-night.jitulead.com', 'reply_to' => 'dukungan@velvet.test', 'verified' => false]);
    }

    public function test_send_test_email_goes_to_the_owner_from_the_agency_sender_and_shows_the_result(): void
    {
        $owner = $this->asOwner();
        Mail::fake();

        Livewire::test(ListTenants::class)
            ->mountAction(TestAction::make('sender')->table($this->velvet))
            ->fillForm(['name' => 'Velvet Night', 'address' => 'halo@velvetnight.jitulead.com', 'reply_to' => '', 'verified' => false])
            ->callAction(TestAction::make('sendTest')->table($this->velvet))
            ->assertNotified('Email uji terkirim');
        Mail::assertSent(AgencySenderCheck::class, fn (AgencySenderCheck $m) => $m->hasTo('pemilik@jitulead.com') && $m->hasFrom('halo@velvetnight.jitulead.com', 'Velvet Night')
            && $m->hasReplyTo('dukungan@velvet.test'));
        $this->assertNull(AgencySenders::of($this->velvet), 'a test does not save');

        [$ok, $message] = AgencySenderAdmin::sendTest($this->velvet, ['name' => 'Velvet', 'address' => 'halo@jitulead.com'], $owner->email);
        $this->assertFalse($ok);
        $this->assertStringContainsString('jitulead.com', $message);
    }

    public function test_a_refused_test_email_shows_why(): void
    {
        $this->refusingMailer();

        [$ok, $message] = AgencySenderAdmin::sendTest($this->velvet, ['name' => 'Velvet', 'address' => 'halo@velvetnight.jitulead.com'], 'pemilik@jitulead.com');

        $this->assertFalse($ok);
        $this->assertStringContainsString('550', $message);
    }

    public function test_the_owner_alert_names_the_agency_and_the_way_back(): void
    {
        $html = (new AgencySenderRefused('Velvet Night', 'halo@velvetnight.jitulead.com', 'pengirim agensi ditolak (kode 550)'))->render();

        $this->assertStringContainsString('Velvet Night', $html);
        $this->assertStringContainsString('Domain sudah diverifikasi di Resend', $html);
    }
}

/** Refuses senders on a jitulead.com subdomain with a 550, as Resend does for a domain that is not verified. */
class RefusingTransport extends AbstractTransport
{
    /** @var list<array{to: string, from: string, name: string}> */
    public array $sent = [];

    /** @var list<string> */
    public array $refused = [];

    public bool $refuse = true;

    public bool $refuseAll = false;

    protected function doSend(SentMessage $message): void
    {
        $email = $message->getOriginalMessage();
        /** @var Address $from */
        $from = $email->getFrom()[0];

        if ($this->refuseAll || ($this->refuse && str_ends_with($from->getAddress(), '.jitulead.com'))) {
            $this->refused[] = $from->getAddress();

            throw new TransportException('Expected response code "250" but got code "550", with message "550 The '.substr(strrchr($from->getAddress(), '@'), 1).' domain is not verified."', 550);
        }

        foreach ($email->getTo() as $to) {
            $this->sent[] = ['to' => $to->getAddress(), 'from' => $from->getAddress(), 'name' => $from->getName()];
        }
    }

    public function __toString(): string
    {
        return 'refusing://';
    }
}
