<?php

namespace Tests\Feature;

use App\Actions\HandleInboundWhatsApp;
use App\Actions\ProvisionTenant;
use App\Ai\AffiliateFacts;
use App\Automation\RetailStages;
use App\Enums\AiMode;
use App\Enums\WaChannelStatus;
use App\Enums\WaChannelType;
use App\Filament\Pages\AffiliateOfferPage;
use App\Models\Affiliate;
use App\Models\AffiliateOffer;
use App\Models\AffiliateProgram;
use App\Models\AiDraft;
use App\Models\ConversionEvent;
use App\Models\Lead;
use App\Models\Shipment;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WaChannel;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Shipping\Carriers\ShipmentStatus;
use App\Store\Affiliates\BuyerOffers;
use App\Store\Affiliates\OfferSettings;
use App\Store\OrderGuard;
use App\Store\StoreSettings;
use App\Support\PhoneNumber;
use App\WhatsApp\GatewayUrlGuard;
use App\WhatsApp\InboundMessage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\StoreTestHelpers;
use Tests\TestCase;

/**
 * Prompt BA: the affiliate programme offered once to buyers whose parcel arrived. Who (delivered + N days, no
 * return/failed delivery/complaint/CS), once per number, STOP, already an affiliate, programme off or unsaved, daily
 * limit, send hours, gateway down, tenant isolation, and no new lead, stage move or conversion event.
 */
class AffiliateBuyerOfferTest extends TestCase
{
    use RefreshDatabase, StoreTestHelpers;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Wednesday 9 December 2026, 09:00 in Jakarta.
        $this->travelTo(Carbon::parse('2026-12-09 09:00', 'Asia/Jakarta'));
        $this->setUpStore();
        $this->shop->forceFill(['timezone' => 'Asia/Jakarta'])->save();

        config(['whatsapp.allow_private_gateway_hosts' => false]);
        GatewayUrlGuard::resolveUsing(fn (string $host) => $host === 'gw.example.com' ? ['93.184.216.34'] : []);
        Http::fake(['gw.example.com/*' => fn () => Http::response(['id' => 'g'.++$this->n]), '*' => Http::response(['ok' => true])]);
    }

    protected function tearDown(): void
    {
        GatewayUrlGuard::resolveUsing(null);
        parent::tearDown();
    }

    /** The programme saved and on (bag 25.000; Silver +3.000), and the offer switch as given. */
    private function program(array $offer = [], bool $enabled = true, ?Tenant $tenant = null, ?array $commissions = null): AffiliateProgram
    {
        return $this->inShop(function () use ($offer, $enabled, $commissions) {
            $program = AffiliateProgram::query()->firstOrNew();
            $program->forceFill(['enabled' => $enabled, 'configured_at' => now(), 'settings' => [
                'commissions' => $commissions ?? [['property_id' => $this->bag->id, 'amount' => 25000]],
                'tiers' => [['name' => 'Starter', 'min' => 0, 'extra' => 0], ['name' => 'Silver', 'min' => 10, 'extra' => 3000]],
                'first_sale_bonus' => 0, 'monthly_bonus_packages' => 0, 'monthly_bonus_amount' => 0, 'buyer_discount' => 0,
                'min_payout' => 50000, 'hold_days' => 7, 'sample_after' => 0, 'payout_day' => 'Jumat', 'captions' => '',
            ]])->save();
            $program->forceFill(['offer' => OfferSettings::clean($offer + ['enabled' => true, 'days_after' => 3, 'daily_limit' => 30], $program)])->save();

            return $program;
        }, $tenant);
    }

    private function channel(?Tenant $tenant = null, WaChannelStatus $status = WaChannelStatus::Connected): WaChannel
    {
        return $this->inShop(fn () => WaChannel::query()->where('type', WaChannelType::Gateway)->first() ?? WaChannel::create([
            'type' => WaChannelType::Gateway, 'name' => 'Suci', 'phone' => '+6281100000002',
            'status' => $status, 'position' => 1, 'ai_mode' => AiMode::Off,
            'credentials' => ['base_url' => 'https://gw.example.com', 'api_key' => 'k', 'signing_secret' => 's'],
        ]), $tenant);
    }

    /** A buyer whose parcel was delivered $days ago, in "Selesai". */
    private function buyer(string $phone = '081234567890', int $days = 4, array $shipment = [], ?Tenant $tenant = null, string $name = 'sari dewi'): Lead
    {
        $tenant ??= $this->shop;
        $this->channel($tenant);

        return $this->inShop(function () use ($phone, $days, $shipment, $tenant, $name) {
            $lead = Lead::create(['name' => $name, 'phone' => $phone, 'stage_id' => (new RetailStages)->stage(RetailStages::DONE)->id, 'owner_id' => $this->adminOf($tenant)->id]);
            Shipment::create($shipment + ['lead_id' => $lead->id, 'provider' => 'manual', 'client_order_no' => 'X-'.$lead->id.'-'.Str::random(4), 'awb' => 'JNE'.random_int(100000, 999999),
                'courier' => 'JNE REG', 'state' => Shipment::SHIPPED, 'status' => ShipmentStatus::DELIVERED, 'final_at' => now()->subDays($days)]);

            return $lead->fresh();
        }, $tenant);
    }

    private function offerRun(?Tenant $tenant = null): array
    {
        return app(BuyerOffers::class)->run(($tenant ?? $this->shop)->fresh());
    }

    /** @return list<string> */
    private function offers(?Tenant $tenant = null): array
    {
        return $this->inShop(fn () => WaMessage::query()->where('origin', BuyerOffers::ORIGIN)->where('direction', 'out')->orderBy('id')->pluck('body')->all(), $tenant);
    }

    private function at(string $local): void
    {
        $this->travelTo(Carbon::parse($local, 'Asia/Jakarta'));
    }

    private function inbound(string $text, string $phone = '081234567890'): WaMessage
    {
        $channel = $this->channel();

        return $this->inShop(fn () => app(HandleInboundWhatsApp::class)->message($channel, new InboundMessage(
            'in-'.++$this->n, PhoneNumber::normalize($phone), 'text', $text, null, CarbonImmutable::now(), 'Sari Dewi',
        )));
    }

    // ---- Sending -------------------------------------------------------------------------------------------------

    public function test_off_by_default_nothing_is_sent(): void
    {
        $this->buyer();
        $this->inShop(fn () => AffiliateProgram::query()->forceCreate(['enabled' => true, 'configured_at' => now(), 'settings' => ['commissions' => [['property_id' => $this->bag->id, 'amount' => 25000]]]]));

        $this->assertFalse($this->inShop(fn () => AffiliateProgram::current()->offer()->enabled));
        $this->assertSame(0, $this->offerRun()['sent']);
        Artisan::call('affiliates:offer-buyers');
        $this->assertSame([], $this->offers());
    }

    public function test_an_eligible_buyer_gets_one_offer_with_the_saved_numbers_on_the_gateway_and_nothing_else_changes(): void
    {
        $this->program();
        $lead = $this->buyer();
        $leads = $this->inShop(fn () => Lead::query()->count());

        Artisan::call('affiliates:offer-buyers');

        $offers = $this->offers();
        $this->assertCount(1, $offers);
        $this->assertStringContainsString('Halo kak Sari, terima kasih', $offers[0]);
        $this->assertStringContainsString('mulai Rp25.000', $offers[0]);
        $this->assertStringContainsString('sampai Rp28.000', $offers[0]);
        $this->assertStringContainsString('https://quicker.id/afiliasi', $offers[0]);
        $this->assertStringContainsString('balas STOP', $offers[0]);

        $this->inShop(function () use ($lead, $leads) {
            $this->assertSame(1, WaMessage::query()->where('direction', 'out')->count(), 'No introduction message before the offer.');
            $this->assertSame('Suci', WaMessage::query()->where('origin', BuyerOffers::ORIGIN)->first()->channel->name);
            $row = AffiliateOffer::query()->sole();
            $this->assertSame(AffiliateOffer::SENT, $row->status);
            $this->assertSame(OrderGuard::hash('+6281234567890'), $row->phone_hash);
            $this->assertStringNotContainsString('6281234567890', json_encode($row->toArray()));
            $this->assertSame($leads, Lead::query()->count(), 'No new lead.');
            $this->assertSame($lead->stage_id, $lead->fresh()->stage_id, 'The stage does not move.');
            $this->assertSame(0, ConversionEvent::query()->count(), 'No event to Meta.');
        });

        // Once per number, for life: a later run and a second delivered parcel send nothing.
        $this->at('2026-12-10 09:00');
        $this->inShop(fn () => Shipment::create(['lead_id' => $lead->id, 'provider' => 'manual', 'client_order_no' => 'Y-'.$lead->id, 'awb' => 'JNE1', 'courier' => 'JNE REG',
            'state' => Shipment::SHIPPED, 'status' => ShipmentStatus::DELIVERED, 'final_at' => now()->subDays(5)]));
        $this->offerRun();
        $this->at('2027-01-20 09:00');
        $this->offerRun();
        $this->assertCount(1, $this->offers());
    }

    public function test_only_after_the_days_set_since_delivery_and_within_90_days(): void
    {
        $this->program(['days_after' => 5]);
        $this->buyer('081200000001', 4);
        $this->buyer('081200000002', 91);

        $this->assertSame(0, $this->offerRun()['sent']);

        $this->at('2026-12-10 09:00');
        $this->assertSame(1, $this->offerRun()['sent']);
        $this->assertSame(OrderGuard::hash('+6281200000001'), $this->inShop(fn () => AffiliateOffer::query()->sole()->phone_hash));
    }

    public function test_return_failed_delivery_cancel_complaint_and_cs_handoff_are_never_offered(): void
    {
        $this->program();
        $this->buyer('081200000001', 4, ['events' => [['status' => ShipmentStatus::DELIVERY_FAILED, 'at' => now()->subDays(6)->toIso8601String()], ['status' => ShipmentStatus::DELIVERED, 'at' => now()->subDays(4)->toIso8601String()]]]);
        $returned = $this->buyer('081200000002');
        $this->inShop(fn () => Shipment::create(['lead_id' => $returned->id, 'provider' => 'manual', 'client_order_no' => 'R-'.$returned->id, 'awb' => 'JNE2', 'courier' => 'JNE REG',
            'state' => Shipment::SHIPPED, 'status' => ShipmentStatus::RETURNED, 'final_at' => now()->subDays(10)]));
        $lost = $this->buyer('081200000003');
        $this->inShop(fn () => $lost->forceFill(['stage_id' => (new RetailStages)->stage(RetailStages::CANCELLED)->id])->save());

        // A complaint written after the parcel arrived, then nothing from the shop for days.
        $this->buyer('081200000004');
        $this->travelTo(now()->subDays(3));
        $this->inbound('kak tasnya sobek di bagian resleting', '081200000004');
        $this->buyer('081200000005');
        $this->inbound('Halo kak', '081200000005');
        $this->buyer('081200000006');
        $this->inbound('stop', '081200000006');
        $this->travelBack();
        $this->at('2026-12-09 09:00');

        // CS took over (AI paused) and a handoff to CS.
        $this->inShop(function () {
            WaConversation::query()->where('phone', '+6281200000005')->firstOrFail()->forceFill(['ai_paused_until' => now()->addHour()])->save();
        });
        $handoff = $this->buyer('081200000007');
        $this->inShop(function () use ($handoff) {
            $c = WaConversation::create(['lead_id' => $handoff->id, 'phone' => '+6281200000007']);
            $m = $c->messages()->create(['channel_id' => $this->channel()->id, 'direction' => 'in', 'type' => 'text', 'body' => 'mau bicara dengan orang', 'status' => 'delivered', 'sent_at' => now()->subDays(2)]);
            AiDraft::create(['conversation_id' => $c->id, 'message_id' => $m->id, 'body' => '-', 'status' => AiDraft::HANDOFF, 'reason' => 'minta orang']);
        });

        $this->assertSame(0, $this->offerRun()['sent']);
        $this->assertSame([], $this->offers());

        $why = $this->inShop(fn () => Shipment::query()->with('lead.stage')->where('status', ShipmentStatus::DELIVERED)->get()
            ->mapWithKeys(fn (Shipment $s) => [$s->lead->phone => app(BuyerOffers::class)->why($s)])->all());
        $this->assertSame('ada gagal antar atau retur', $why['+6281200000001']);
        $this->assertSame('ada gagal antar atau retur', $why['+6281200000002']);
        $this->assertSame('pesanan dibatalkan', $why['+6281200000003']);
        $this->assertStringStartsWith('ada keluhan', $why['+6281200000004']);
        $this->assertSame('chat sedang ditangani CS', $why['+6281200000005']);
        $this->assertSame('sudah pernah ditawari atau menolak', $why['+6281200000006'], 'STOP is recorded while the switch is on.');
        $this->assertSame('chat diserahkan ke CS', $why['+6281200000007']);
    }

    public function test_an_affiliate_and_a_number_the_shop_wrote_to_today_are_skipped(): void
    {
        $this->program();
        $this->buyer('081200000001');
        $this->inShop(fn () => Affiliate::query()->forceCreate(['phone_hash' => OrderGuard::hash('+6281200000001'), 'code' => 'SARI7KQ', 'nickname' => 'Sari',
            'payout_provider' => 'BCA', 'payout_number' => '1', 'payout_holder' => 'Sari', 'status' => Affiliate::ACTIVE, 'terms_accepted_at' => now()]));

        $other = $this->buyer('081200000002');
        $this->inShop(function () use ($other) {
            $c = WaConversation::create(['lead_id' => $other->id, 'phone' => '+6281200000002']);
            $c->messages()->create(['channel_id' => $this->channel()->id, 'direction' => 'out', 'type' => 'text', 'body' => 'Ulasan', 'status' => 'sent', 'sent_at' => now()->subHours(3), 'origin' => 'agent']);
        });

        $this->assertSame(0, $this->offerRun()['sent']);

        // A full day after the shop's last message, the second buyer gets it.
        $this->at('2026-12-10 09:00');
        $this->assertSame(1, $this->offerRun()['sent']);
        $this->assertSame([OrderGuard::hash('+6281200000002')], $this->inShop(fn () => AffiliateOffer::query()->pluck('phone_hash')->all()));
    }

    public function test_programme_off_or_without_saved_commissions_sends_nothing(): void
    {
        $this->buyer();
        $this->program([], enabled: false);
        $this->assertSame(0, $this->offerRun()['sent']);

        $this->program([], enabled: true, commissions: []);
        $this->assertSame('komisi produk belum disimpan', $this->offerRun()['waiting']);

        $this->inShop(fn () => AffiliateProgram::query()->update(['configured_at' => null]));
        $this->assertSame(0, $this->offerRun()['sent']);
        $this->assertSame([], $this->offers());
    }

    public function test_daily_limit_one_at_a_time_and_the_rest_the_next_day(): void
    {
        $this->program(['daily_limit' => 2]);
        $this->buyer('081200000001', 6);
        $this->buyer('081200000002', 5);
        $this->buyer('081200000003', 4);

        $this->assertSame(1, $this->offerRun()['sent']);
        $this->assertSame('jeda antar pesan', $this->offerRun()['waiting'], 'One message per run, a few minutes apart.');
        $this->at('2026-12-09 09:05');
        $this->assertSame(1, $this->offerRun()['sent']);
        $this->at('2026-12-09 09:10');
        $this->assertSame('batas harian tercapai', $this->offerRun()['waiting']);
        $this->assertCount(2, $this->offers());

        $this->at('2026-12-10 08:00');
        $this->assertSame(1, $this->offerRun()['sent']);
        $this->assertSame(
            array_map(fn ($p) => OrderGuard::hash($p), ['+6281200000001', '+6281200000002', '+6281200000003']),
            $this->inShop(fn () => AffiliateOffer::query()->orderBy('id')->pluck('phone_hash')->all()),
            'Oldest delivery first.',
        );
    }

    public function test_only_monday_to_saturday_from_8_to_20(): void
    {
        $this->program();
        $this->buyer();

        $this->at('2026-12-09 07:59');
        $this->assertSame('di luar jam kirim', $this->offerRun()['waiting']);
        $this->at('2026-12-09 20:00');
        $this->assertSame('di luar jam kirim', $this->offerRun()['waiting']);
        $this->at('2026-12-13 10:00'); // Sunday
        $this->assertSame('di luar jam kirim', $this->offerRun()['waiting']);
        $this->assertSame([], $this->offers());

        $this->at('2026-12-14 08:00');
        $this->assertSame(1, $this->offerRun()['sent']);
    }

    public function test_a_disconnected_gateway_waits_and_no_other_number_is_used(): void
    {
        $this->program();
        $this->buyer();
        $this->inShop(function () {
            WaChannel::query()->update(['status' => WaChannelStatus::Disconnected->value]);
            WaChannel::create(['type' => WaChannelType::Official, 'name' => 'Resmi', 'phone' => '+6281100000009', 'status' => WaChannelStatus::Connected, 'position' => 2, 'ai_mode' => AiMode::Off, 'credentials' => []]);
        });

        $this->assertSame('nomor gateway tidak tersambung', $this->offerRun()['waiting']);
        $this->assertSame(0, $this->inShop(fn () => AffiliateOffer::query()->count()), 'Nothing recorded: it waits.');
        $this->assertSame(0, $this->inShop(fn () => WaMessage::query()->where('direction', 'out')->count()));

        $this->inShop(fn () => WaChannel::query()->where('type', WaChannelType::Gateway)->update(['status' => WaChannelStatus::Connected->value]));
        $this->assertSame(1, $this->offerRun()['sent']);
    }

    public function test_stop_after_the_offer_is_recorded_gets_no_ai_reply_and_is_never_offered_again(): void
    {
        $this->program();
        $lead = $this->buyer();
        $this->offerRun();

        $this->at('2026-12-09 10:00');
        $reply = $this->inbound('STOP');

        $this->inShop(function () use ($reply, $lead) {
            $row = AffiliateOffer::query()->sole();
            $this->assertNotNull($row->opted_out_at);
            $this->assertSame($reply->id, (int) $row->opt_out_message_id);
            $this->assertTrue(BuyerOffers::silences($reply));
            $this->assertTrue($lead->activities()->where('body', 'like', '%tidak akan ditawari program afiliasi lagi%')->exists());
            $this->assertSame(['sent' => 1, 'joined' => 0, 'stopped' => 1, 'failed' => 0, 'today' => 1], BuyerOffers::stats());
        });

        // Another question is answered as usual (not silenced).
        $this->assertFalse($this->inShop(fn () => BuyerOffers::silences($this->inbound('Komisinya kapan dibayar kak?'))));
    }

    public function test_stop_before_any_offer_is_kept_while_the_switch_is_on(): void
    {
        $this->program();
        $this->buyer('081200000001', 1);
        $this->inbound('berhenti kirim pesan', '081200000001');

        $this->inShop(fn () => $this->assertSame(AffiliateOffer::OPTED_OUT, AffiliateOffer::query()->sole()->status));
        $this->at('2026-12-12 09:00');
        $this->assertSame(0, $this->offerRun()['sent']);
    }

    public function test_another_agency_buyers_are_never_offered(): void
    {
        $this->program();
        $other = app(ProvisionTenant::class)('Toko Lain', 'toko-lain', User::factory()->create(), 'retail');
        $other->forceFill(['timezone' => 'Asia/Jakarta'])->save();
        $this->makeStore($other, 'lain');
        $this->buyer('081200000009', 4, [], $other);

        $this->assertSame(0, $this->offerRun()['sent']);
        $this->assertSame(0, $this->offerRun($other)['sent'], 'The other agency has no programme or switch.');
        $this->assertSame([], $this->offers($other));
    }

    // ---- Settings page and privacy -------------------------------------------------------------------------------

    public function test_the_page_refuses_promises_and_short_links_and_saves_the_switch(): void
    {
        $this->program([], enabled: true);
        $this->inShop(fn () => AffiliateProgram::query()->update(['offer' => null]));
        $this->actingInTenant($this->adminOf($this->shop), $this->shop);

        $page = Livewire::test(AffiliateOfferPage::class)
            ->assertFormSet(['enabled' => false, 'days_after' => 3, 'daily_limit' => 30])
            ->assertSee('Quicker Partner');

        $page->fillForm(['enabled' => true, 'text' => 'Pasti untung jutaan! {tautan}'])->call('save')->assertHasErrors(['data.text']);
        $page->fillForm(['text' => 'Daftar di bit.ly/abc {nama}'])->call('save')->assertHasErrors(['data.text']);
        $page->fillForm(['enabled' => true, 'days_after' => 5, 'daily_limit' => 20, 'text' => OfferSettings::DEFAULT_TEXT])->call('save')->assertHasNoErrors();

        $offer = $this->inShop(fn () => AffiliateProgram::current()->offer());
        $this->assertTrue($offer->enabled);
        $this->assertSame(5, $offer->daysAfter);
        $this->assertSame(20, $offer->dailyLimit);

        $privacy = $this->inShop(fn () => (new StoreSettings(Store::current()))->page('privasi')['html']);
        $this->assertStringContainsString('Tawaran program afiliasi', $privacy);
    }

    public function test_the_ai_facts_never_promise_income(): void
    {
        $this->program();
        $facts = $this->inShop(fn () => AffiliateFacts::instructions());
        $this->assertStringContainsString('penghasilan pasti', $facts);
    }
}
