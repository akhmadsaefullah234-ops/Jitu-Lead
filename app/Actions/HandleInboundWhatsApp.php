<?php

namespace App\Actions;

use App\Ai\AiSettings;
use App\Ai\PaymentProofReply;
use App\Ai\ReplyTiming;
use App\Automation\DigitalStageAutomation;
use App\Automation\PropertyStageAutomation;
use App\Automation\StageAutomation;
use App\Catalog\ProductMatcher;
use App\Enums\AiMode;
use App\Enums\MessageStatus;
use App\Enums\WaChannelStatus;
use App\FollowUps\AskProduct;
use App\Jobs\FetchWhatsAppMedia;
use App\Leads\ChatShippingDetails;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\Stage;
use App\Models\Tenant;
use App\Models\WaChannel;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Push\Alerts;
use App\Reviews\ReviewCandidates;
use App\Store\Affiliates\BuyerOffers;
use App\Store\CodConfirmation;
use App\Store\Customers\CustomerLogin;
use App\Support\CurrentTenant;
use App\Tracking\PipelineConversions;
use App\WhatsApp\ChannelAlerts;
use App\WhatsApp\GatewayRejectedAlert;
use App\WhatsApp\InboundMessage;
use App\WhatsApp\MediaStore;
use App\WhatsApp\MessageContent;
use App\WhatsApp\StatusUpdate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns what a provider reports into CRM data: a chat from a new number
 * becomes a lead and goes through the assignment rules (PRD F9).
 */
class HandleInboundWhatsApp
{
    public function __construct(private AssignLead $assign, private CurrentTenant $current, private ProductMatcher $products) {}

    /**
     * Must run with the channel's tenant as the current tenant.
     */
    public function message(WaChannel $channel, InboundMessage $incoming): ?WaMessage
    {
        if (WaMessage::query()->where('channel_id', $channel->getKey())->where('external_id', $incoming->externalId)->exists()) {
            // Providers retry deliveries; each message is stored once. A message sent from the CRM also comes back
            // from the gateway as the account's own message, with the id the CRM saved when it sent it.
            return null;
        }

        if ($incoming->type === 'reaction') {
            // A reaction is never a message of its own: it goes on the message it reacts to.
            $this->react($incoming);

            return null;
        }

        if ($incoming->fromMe && CustomerLogin::isCodeMessage($incoming->body)) {
            // A store sign-in code (Prompt AX) reported back by the gateway: never stored, read by the AI, or answered.
            return null;
        }

        if ($incoming->fromMe) {
            return $this->fromPhone($channel, $incoming);
        }

        $lead = null;
        $isNewLead = false;

        [$media, $fileBytes] = $this->splitMedia($incoming);

        try {
            $message = DB::transaction(function () use ($channel, $incoming, $media, &$lead, &$isNewLead) {
                $lead = Lead::query()->where('phone', $incoming->from)->latest('id')->first();
                $isNewLead = $lead === null;
                $lead ??= $this->createLead($incoming);

                $conversation = WaConversation::query()->firstOrCreate(
                    ['lead_id' => $lead->getKey()],
                    ['phone' => $incoming->from],
                );

                $message = $conversation->messages()->create([
                    'channel_id' => $channel->getKey(),
                    'direction' => 'in',
                    'type' => $incoming->type,
                    'body' => $incoming->body,
                    'media' => $media === [] ? null : $media,
                    'status' => MessageStatus::Delivered,
                    'external_id' => $incoming->externalId,
                    'sent_at' => $incoming->sentAt,
                ]);

                $conversation->forceFill([
                    'last_inbound_at' => $incoming->sentAt,
                    'last_inbound_channel_id' => $channel->getKey(),
                    'last_message_at' => $incoming->sentAt,
                    'unread_count' => $conversation->unread_count + 1,
                ]);

                if ($incoming->referral !== null) {
                    // A new ad click starts a new window, which opens once the agent replies.
                    $conversation->forceFill([
                        'ad_entry_at' => $incoming->sentAt,
                        'free_window_ends_at' => null,
                        'ad_data' => $incoming->referral,
                    ]);
                }

                $conversation->save();

                $this->rememberAd($lead, $incoming, $isNewLead);

                $lead->activities()->create([
                    'type' => 'whatsapp_in',
                    'body' => 'Chat WhatsApp masuk',
                    'meta' => ['message_id' => $message->getKey()],
                ]);

                return $message;
            });

            $this->keepMedia($message, $fileBytes);
            $this->orderDetails($lead, $message);
            // The buyer's OK to a store COD order waiting for it (App\Store\CodConfirmation), before the AI reads the chat.
            $isNewLead ?: app(CodConfirmation::class)->inbound($lead, $message);
            $isNewLead ?: $this->automate($lead, $message);
            $this->queueAiReply($channel, $message);
            $this->alert($lead, $message, $isNewLead, $incoming);

            return $message;
        } catch (UniqueConstraintViolationException) {
            return null; // The same delivery arrived twice at once.
        }
    }

    /**
     * A reply an agent typed in the WhatsApp app on the phone of a gateway number. It is shown in the Inbox as
     * an outgoing message and counts as the lead being attended to, and the AI steps back as when an agent
     * sends from the CRM (Arahan AI > "AI diam setelah agen membalas"). It is not a customer message: no AI reply,
     * no alert, no unread count. A shop's follow-ups keep their schedule; a property agency's sequence stops, as
     * a person took the chat over (PropertyFollowUps::tookOver). A number that is not a lead yet is ignored unless
     * configured otherwise.
     */
    private function fromPhone(WaChannel $channel, InboundMessage $incoming): ?WaMessage
    {
        [$media, $fileBytes] = $this->splitMedia($incoming);

        try {
            $message = DB::transaction(function () use ($channel, $incoming, $media) {
                $lead = Lead::query()->where('phone', $incoming->from)->latest('id')->first();

                if ($lead === null) {
                    if (! config('whatsapp.phone_messages_create_leads')) {
                        return null;
                    }
                    $lead = $this->createLead($incoming);
                }

                $conversation = WaConversation::query()->firstOrCreate(['lead_id' => $lead->getKey()], ['phone' => $incoming->from]);

                $message = $conversation->messages()->create([
                    'channel_id' => $channel->getKey(),
                    'direction' => 'out',
                    'type' => $incoming->type,
                    'body' => $incoming->body,
                    'media' => $media === [] ? null : $media,
                    'status' => MessageStatus::Sent,
                    'external_id' => $incoming->externalId,
                    'sent_at' => $incoming->sentAt,
                    'from_phone' => true,
                ]);

                $conversation->forceFill(['last_message_at' => $incoming->sentAt, 'unread_count' => 0])->save();
                $conversation->pauseAiFor(AiSettings::of($channel->tenant()->first())->agentPauseSeconds());

                $lead->activities()->create([
                    'type' => 'whatsapp_out_phone',
                    'body' => 'Chat WhatsApp dibalas dari aplikasi WhatsApp di HP',
                    'meta' => ['message_id' => $message->getKey()],
                ]);

                return $message;
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        if ($message !== null) {
            $this->keepMedia($message, $fileBytes);

            try {
                app(PropertyStageAutomation::class)->replied($message->conversation->lead, $message);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $message;
    }

    /** @return array{0: array<string, mixed>|null, 1: ?string} the media without the file itself, and the file */
    private function splitMedia(InboundMessage $incoming): array
    {
        // A gateway sends a picture, voice note, sticker or small video inside the webhook; it is kept as a file,
        // never in the database.
        $media = $incoming->media;
        $bytes = null;

        if (in_array($incoming->type, MessageContent::MEDIA_TYPES, true) && is_array($media) && isset($media['data'])) {
            $bytes = base64_decode((string) $media['data'], true) ?: null;
        }

        unset($media['data']);

        return [$media, $bytes];
    }

    private function keepMedia(WaMessage $message, ?string $bytes): void
    {
        try {
            if ($bytes !== null) {
                app(MediaStore::class)->store($message, $bytes);
            } elseif (self::awaitsFile($message)) {
                // The Cloud API, or a gateway with a file too big for its webhook: fetched in the background.
                FetchWhatsAppMedia::dispatch($this->current->id(), $message->getKey());
            }
        } catch (Throwable $e) {
            report($e); // A file that cannot be kept never costs the message.
        }
    }

    /** The message's file is still to be downloaded from the provider. */
    public static function awaitsFile(WaMessage $message): bool
    {
        return in_array($message->type, MessageContent::MEDIA_TYPES, true)
            && isset($message->media['id']) && ! isset($message->media['path']) && ! isset($message->media['error']);
    }

    /**
     * Puts a reaction on the message it reacts to, in the chat with that number. The customer's reaction is kept
     * as "in", one from the business's own WhatsApp app as "out"; an empty emoji takes it off. A reaction to a
     * message the CRM does not have is dropped.
     */
    private function react(InboundMessage $incoming): void
    {
        $reaction = MessageContent::reaction($incoming->media);
        $conversation = WaConversation::query()->where('phone', $incoming->from)->latest('id')->first();

        if ($reaction === null || $conversation === null) {
            return;
        }

        $target = $conversation->messages()->where('external_id', $reaction['message_id'])->first();

        if ($target === null) {
            return;
        }

        $side = $incoming->fromMe ? 'out' : 'in';
        $reactions = array_filter([...(array) $target->reactions, $side => $reaction['emoji']], fn ($v) => is_string($v) && $v !== '');
        $target->forceFill(['reactions' => $reactions === [] ? null : $reactions])->save();
    }

    /** A shop's order details written in the chat (format order, address pieces) go on the lead, AI or not. */
    private function orderDetails(Lead $lead, WaMessage $message): void
    {
        try {
            app(ChatShippingDetails::class)->fromMessage($lead, $message);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A shop's automatic stage moves (payment proof, a cancelled buyer writing again), or a property agency's (the
     * client answering, a lost client writing again). Never costs the message.
     */
    private function automate(Lead $lead, WaMessage $message): void
    {
        try {
            app(StageAutomation::class)->inbound($lead, $message);
            app(PropertyStageAutomation::class)->inbound($lead, $message);
            app(DigitalStageAutomation::class)->inbound($lead, $message);
        } catch (Throwable $e) {
            report($e);
        }

        try {
            // Review Pelanggan (off unless switched on): praise or a photo from a buyer whose parcel arrived becomes a candidate.
            app(ReviewCandidates::class)->inbound($lead, $message);
        } catch (Throwable $e) {
            report($e);
        }

        try {
            // Tawaran afiliasi (Prompt BA): a buyer's STOP is recorded and never offered again.
            app(BuyerOffers::class)->inbound($lead, $message);
        } catch (Throwable $e) {
            report($e);
        }

        try {
            // Pelacakan iklan > "Klien membalas pertama kali": a Contact event, once per lead, when switched on.
            app(PipelineConversions::class)->clientReplied($lead, $message);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** A push notification to the people who should see this right away. Never allowed to break receiving the message. */
    private function alert(Lead $lead, WaMessage $message, bool $isNewLead, InboundMessage $incoming): void
    {
        try {
            $alerts = app(Alerts::class);
            $isNewLead ? $alerts->newLead($lead, 'WhatsApp', $incoming->body) : $alerts->newMessage($lead, $message);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function queueAiReply(WaChannel $channel, WaMessage $message): void
    {
        if (BuyerOffers::silences($message)) {
            return; // The buyer's STOP to the affiliate offer (Prompt BA) needs no answer.
        }

        if (self::aiAnswers($channel, $message) && ! self::awaitsFile($message)) {
            // A voice note still being downloaded is answered once its file is in (FetchWhatsAppMedia).
            ReplyTiming::queue($this->current->get(), $channel, $message);
        } elseif ($channel->ai_mode !== null && $channel->ai_mode !== AiMode::Off && $message->direction === 'in' && PaymentProofReply::flagged($message)) {
            // A transfer proof Otomatisasi tahap flagged gets the system's fixed reply (App\Ai\PaymentProofReply), not the model's.
            ReplyTiming::queue($this->current->get(), $channel, $message);
        }
    }

    /**
     * Whether the AI looks at this message: text, a location, a voice note. Stickers, reactions, pictures and
     * the rest never start a reply on their own; they are only context.
     */
    public static function aiAnswers(?WaChannel $channel, WaMessage $message): bool
    {
        return $channel?->ai_mode !== null && $channel->ai_mode !== AiMode::Off && $message->direction === 'in'
            && in_array($message->type, ['text', 'location', 'audio'], true);
    }

    public function status(WaChannel $channel, StatusUpdate $update): void
    {
        $message = WaMessage::query()->where('channel_id', $channel->getKey())->where('external_id', $update->externalId)->first();

        if ($message === null) {
            return;
        }

        if ($update->status === MessageStatus::Failed) {
            $message->update(['status' => MessageStatus::Failed, 'error' => $update->error]);

            return;
        }

        if ($update->status->rank() > $message->status->rank()) {
            $message->update(['status' => $update->status]);
        }
    }

    /** `$reason`: why the gateway says the login needs a new scan, e.g. "perangkat tertaut dilepas dari HP". */
    public function session(WaChannel $channel, string $state, ?string $reason = null): void
    {
        if ($state === 'needs_relink') {
            $alreadyFlagged = $channel->status === WaChannelStatus::NeedsRelink;
            $channel->markNeedsRelink($reason ? "Perlu scan QR ulang: {$reason}." : null);

            // Tell the admins once per incident, not on every repeated event from the gateway.
            if (! $alreadyFlagged) {
                app(ChannelAlerts::class)->relink($channel, $reason);
            }

            return;
        }

        if ($state === 'rejected') {
            // WhatsApp refuses the gateway (405), not this login: never "scan ulang"; the platform owner handles it.
            $channel->markDisconnected(GatewayRejectedAlert::TEXT);
            GatewayRejectedAlert::tell($channel);

            return;
        }

        $state === 'connected' ? $channel->markConnected() : $channel->markDisconnected($state === 'qr_required' ? 'Perlu scan QR ulang.' : 'Sesi terputus.');
    }

    /**
     * The ad a chat came from goes on the lead (id, title, link), and the lead gets the product the ad or the
     * first message points to (App\Catalog\ProductMatcher). A lead still without a product gets one from a later
     * message: a number answering the "Tanya produk" list, or words naming a product. A product never stops the
     * message from being saved.
     */
    private function rememberAd(Lead $lead, InboundMessage $incoming, bool $isNewLead): void
    {
        $ad = $incoming->referral;

        if ($ad !== null) {
            $lead->forceFill([
                'ad_id' => $ad['source_id'] ?? null,
                'ad_title' => $ad['headline'] ?? (filled($ad['body'] ?? null) ? mb_substr($ad['body'], 0, 255) : null),
                'ad_url' => $ad['source_url'] ?? null,
                'custom_fields' => ['iklan' => $ad] + (array) $lead->custom_fields,
            ])->save();
        }

        // A lead still without a product: a number answering the "Tanya produk" list, or a later message naming one.
        $later = $ad === null && ! $isNewLead && $lead->property_id === null;

        if ($ad === null && ! $isNewLead && ! $later) {
            return;
        }

        try {
            if ($later && AskProduct::answer($lead, $incoming->body) !== null) {
                return;
            }

            $this->products->assign($lead, $ad, $isNewLead || $later ? $incoming->body : null);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function createLead(InboundMessage $incoming): Lead
    {
        $fromAd = $incoming->referral !== null;
        $source = LeadSource::query()->firstOrCreate(
            ['name' => $fromAd ? 'Iklan Meta' : 'WhatsApp'],
            ['type' => $fromAd ? 'ads' : 'whatsapp'],
        );

        $stage = Stage::query()->where('type', 'open')->orderBy('position')->firstOrFail();

        $lead = Lead::create([
            'name' => $incoming->contactName ?: $incoming->from,
            'phone' => $incoming->from,
            'lead_source_id' => $source->getKey(),
            'stage_id' => $stage->getKey(),
            'owner_id' => $this->assign->nextAgent()?->getKey(),
            'interest' => 'warm',
            'next_action' => $stage->default_action,
            'next_action_due_at' => $stage->default_due_hours === null ? null : now()->addHours($stage->default_due_hours),
            'custom_fields' => $fromAd ? ['iklan' => $incoming->referral] : null,
        ]);

        $lead->activities()->create(['type' => 'created', 'body' => 'Lead dibuat dari chat WhatsApp']);

        return $lead;
    }
}
