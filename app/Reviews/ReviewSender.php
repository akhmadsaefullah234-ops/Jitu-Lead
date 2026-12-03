<?php

namespace App\Reviews;

use App\Actions\SendWhatsAppMessage;
use App\Enums\MessageStatus;
use App\Models\CustomerReview;
use App\Models\Lead;
use App\Models\Property;
use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\WhatsApp\WhatsAppException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Sends approved reviews (Prompt AG) through the normal chat send (SendWhatsAppMessage): a photo or chat picture
 * as an image, a quote as text with the buyer's initials. Every send checks again that the review is approved and
 * allowed by its buyer, and that the feature is on. The AI's sends (forAi) also need the AI switch, take at most two
 * reviews, and happen once per conversation (wa_conversations.reviews_sent_at). Nothing is changed in a review.
 */
final class ReviewSender
{
    public const AI_MAX = 2;

    public const AI_ORIGIN = 'ai';

    /** Approved and allowed reviews the system can send, the product's own (and its variant) first. */
    public static function candidates(?Property $product, ?string $variant = null): Collection
    {
        $variants = collect(explode(';', (string) $variant))->map(fn ($v) => mb_strtolower(trim($v)))->filter(fn ($v) => mb_strlen($v) >= 2);

        return CustomerReview::query()->sendable()->with('product')
            ->where(fn ($q) => $q->whereIn('kind', [CustomerReview::PHOTO, CustomerReview::CHAT])->whereNotNull('path')->orWhere('kind', CustomerReview::QUOTE))
            ->when($product !== null, fn ($q) => $q->where('property_id', $product->getKey()))
            ->latest('id')->limit(50)->get()
            ->sortByDesc(fn (CustomerReview $r) => [$variants->contains(mb_strtolower(trim((string) $r->variant))) ? 1 : 0, $r->kind === CustomerReview::QUOTE ? 0 : 1, $r->getKey()])
            ->values();
    }

    /**
     * Up to two reviews for a doubting buyer of $product (the AI). None without a product: a review is never shown
     * for something else than what the buyer asks about.
     *
     * @return list<int>
     */
    public static function pickForAi(WaConversation $conversation, ?Property $product, ?string $variant): array
    {
        if (! ReviewSettings::aiSends() || $product === null || $conversation->reviews_sent_at !== null) {
            return [];
        }

        return self::candidates($product, $variant)->take(self::AI_MAX)->modelKeys();
    }

    /**
     * The AI's send, once the answer went out (GenerateAiReply::applyActions).
     *
     * @param  list<int>  $ids
     * @return array{status: string, pesan: string}
     */
    public function forAi(WaConversation $conversation, User $actor, array $ids, string $origin = self::AI_ORIGIN): array
    {
        $conversation->refresh();

        if (! ReviewSettings::aiSends() || $conversation->reviews_sent_at !== null) {
            return ['status' => 'dilewati', 'pesan' => 'Review sudah pernah dikirim di chat ini atau saklar mati.'];
        }

        $sent = 0;
        $failed = [];

        foreach (CustomerReview::query()->sendable()->whereKey(array_slice($ids, 0, self::AI_MAX))->get() as $review) {
            try {
                $message = $this->send($conversation->refresh(), $actor, $review, $origin);
                $message->status === MessageStatus::Failed ? $failed[] = (string) $message->error : $sent++;
            } catch (WhatsAppException $e) {
                $failed[] = $e->getMessage();
            }
        }

        if ($sent > 0) {
            $conversation->forceFill(['reviews_sent_at' => now()])->save();
        }

        return ['status' => $sent > 0 ? 'terkirim' : 'gagal', 'pesan' => $sent.' review pelanggan dikirim'.($failed !== [] ? ' (gagal: '.implode('; ', $failed).')' : '')];
    }

    /** One approved, allowed review to the chat. Throws when it may not or cannot be sent. */
    public function send(WaConversation $conversation, User $actor, CustomerReview $review, string $origin = 'agent'): WaMessage
    {
        $review->refresh();

        if (! ReviewSettings::enabled()) {
            throw new WhatsAppException('Review Pelanggan belum diaktifkan.');
        }

        if (! $review->isSendable()) {
            throw new WhatsAppException('Review ini belum disetujui admin atau belum diizinkan pembelinya.');
        }

        $sender = app(SendWhatsAppMessage::class)->from($origin);

        $message = match (true) {
            $review->kind === CustomerReview::QUOTE => $sender($conversation, $actor, self::quoteText($review)),
            $review->sendsAsFile() && Storage::disk('local')->exists((string) $review->path) => $sender->sendFile($conversation, $actor, (string) $review->path,
                (string) ($review->original_name ?: basename((string) $review->path)), self::caption($review)),
            default => throw new WhatsAppException('Review ini tidak bisa dikirim dari sistem (video atau file hilang). Unduh dan kirim dari HP.'),
        };

        if ($message->status !== MessageStatus::Failed) {
            $conversation->lead?->activities()->create(['user_id' => $origin === self::AI_ORIGIN ? null : $actor->getKey(), 'type' => 'review_sent',
                'body' => ($origin === self::AI_ORIGIN ? 'AI' : $actor->name).' mengirim review pelanggan: '.$review->label(), 'meta' => ['review_id' => $review->getKey(), 'message_id' => $message->getKey()]]);
        }

        return $message;
    }

    public static function quoteText(CustomerReview $review): string
    {
        return 'Ulasan pembeli kami'.($review->product ? " untuk {$review->product->name}".($review->variant ? " ({$review->variant})" : '') : '').":\n“".trim((string) $review->quote)."”\n– ".ReviewText::initials($review->lead?->name);
    }

    public static function caption(CustomerReview $review): string
    {
        return 'Ulasan pembeli kami'.($review->product ? " untuk {$review->product->name}".($review->variant ? " ({$review->variant})" : '') : '').' 😊';
    }

    /** The default text of the permission request (the admin may edit it before sending). */
    public static function permissionText(Lead $lead, ?CustomerReview $review = null): string
    {
        $name = trim((string) $lead->name) !== '' ? ' '.trim(explode(' ', trim((string) $lead->name))[0]) : '';

        return "Halo kak{$name}, terima kasih sudah berbelanja dan berbagi pengalamannya 🙏\n"
            .'Boleh kami tampilkan ulasan kakak'.($review?->product ? " tentang {$review->product->name}" : '').' ke calon pembeli lain? Nama, nomor HP, dan alamat kakak kami sembunyikan. '
            .'Balas YA bila berkenan, atau TIDAK bila keberatan. Izin bisa dicabut kapan saja.';
    }

    /** Sends the permission request the admin wrote, for these reviews of the same buyer. */
    public function requestPermission(Lead $lead, User $actor, string $text, Collection $reviews): WaMessage
    {
        $conversation = $lead->conversation;

        if ($conversation === null) {
            throw new WhatsAppException('Pembeli ini belum punya percakapan WhatsApp.');
        }

        $message = app(SendWhatsAppMessage::class)->from('agent')($conversation, $actor, trim($text));

        if ($message->status === MessageStatus::Failed) {
            return $message;
        }

        foreach ($reviews as $review) {
            $review->forceFill(['permission' => 'requested', 'permission_at' => now(), 'permission_message_id' => $message->getKey()])->save();
        }

        $lead->activities()->create(['user_id' => $actor->getKey(), 'type' => 'review_permission', 'body' => $actor->name.' meminta izin menampilkan review pembeli',
            'meta' => ['review_ids' => $reviews->modelKeys(), 'message_id' => $message->getKey()]]);

        return $message;
    }
}
