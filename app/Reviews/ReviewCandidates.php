<?php

namespace App\Reviews;

use App\Ai\PaymentProofReply;
use App\Models\CustomerReview;
use App\Models\Lead;
use App\Models\Shipment;
use App\Models\WaMessage;
use App\Shipping\Carriers\ShipmentStatus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Review Pelanggan (Prompt AG) from incoming chats, when the agency switched the feature on:
 * - a candidate from a buyer whose parcel was DELIVERED: praise in words (ReviewText::praise) as a quote, or a
 *   photo or video they sent after it arrived. Never a complaint, a payment proof, a parcel label, an address, a
 *   question. Never approved on its own: an admin approves it in Review Pelanggan.
 * - the buyer's answer to the permission request the admin sent (the message right after it, a clear yes or no).
 */
final class ReviewCandidates
{
    private const YES = '/^\s*(?:ya+|iya+|iyaa*|yes|y|boleh|bolehh*|silakan|silahkan|monggo|oke+|ok+|okay|siap|sip+|setuju|gpp|gapapa|ga papa|nggak papa|tidak apa-apa)(?:\s+(?:kak|ka|kk|min|gan|sis|boleh|silakan|silahkan|aja|saja|kok|ya|dong))*\s*[.!🙏👍😊]*\s*$/iu';

    private const NO = '/^\s*(?:tidak|tdk|gak|ga|nggak|ngga|enggak|jangan|no|nope|gausah|ga usah|gak usah|tidak usah|tidak boleh|gak boleh|ga boleh|jgn)(?:\s+\S+){0,3}\s*[.!]*\s*$/iu';

    public function inbound(Lead $lead, WaMessage $message): void
    {
        if ($message->direction !== 'in' || ! ReviewSettings::enabled()) {
            return;
        }

        if ($this->permissionAnswer($lead, $message)) {
            return;
        }

        if (! self::delivered($lead) || CustomerReview::query()->whereJsonContains('message_ids', $message->getKey())->exists()) {
            return;
        }

        $text = trim((string) $message->body);

        if ($message->type === 'text') {
            if (ReviewText::praise($text)) {
                $this->candidate($lead, $message, CustomerReview::QUOTE, ReviewText::mask($text, $lead));
            }

            return;
        }

        // A picture or video after the parcel arrived, unless it is a transfer proof, a label or comes with a complaint.
        if (in_array($message->type, ['image', 'video'], true) && ! PaymentProofReply::flagged($message)
            && ($text === '' || (! ReviewText::complaint($text) && ! ReviewText::sensitive($text) && ! str_contains($text, '?')))
            && $message->sent_at !== null && $message->sent_at->gte(self::deliveredAt($lead))) {
            $this->candidate($lead, $message, $message->type === 'image' ? CustomerReview::PHOTO : CustomerReview::VIDEO, $text !== '' ? ReviewText::mask($text, $lead) : null);
        }
    }

    public static function delivered(Lead $lead): bool
    {
        return Shipment::query()->where('lead_id', $lead->getKey())->where('status', ShipmentStatus::DELIVERED)->exists();
    }

    private static function deliveredAt(Lead $lead): \DateTimeInterface
    {
        $at = Shipment::query()->where('lead_id', $lead->getKey())->where('status', ShipmentStatus::DELIVERED)->min('final_at');

        return $at !== null ? now()->parse($at)->subDay() : now()->subYears(5);
    }

    private function candidate(Lead $lead, WaMessage $message, string $kind, ?string $quote): CustomerReview
    {
        $review = CustomerReview::query()->create([
            'lead_id' => $lead->getKey(), 'property_id' => $lead->property_id, 'variant' => $lead->variant ? Str::limit((string) $lead->variant, 117) : null,
            'kind' => $kind, 'quote' => $quote, 'message_ids' => [$message->getKey()], 'source' => 'auto', 'status' => CustomerReview::CANDIDATE,
        ]);

        self::copyFile($review, $message);

        return $review;
    }

    /**
     * The photo or video of the review's message, copied to the review's own place (the chat can be deleted). A
     * picture WhatsApp cannot send back (WebP and the like) becomes a JPEG. Called again later when the file was
     * still downloading.
     */
    public static function copyFile(CustomerReview $review, ?WaMessage $message = null): void
    {
        if (filled($review->path) || ! in_array($review->kind, [CustomerReview::PHOTO, CustomerReview::VIDEO], true)) {
            return;
        }

        $message ??= WaMessage::query()->whereKey((array) $review->message_ids)->first();
        $source = $message?->media['path'] ?? null;
        $disk = Storage::disk('local');

        if (! is_string($source) || ! $disk->exists($source)) {
            return;
        }

        $mime = (string) ($message->media['mime_type'] ?? $disk->mimeType($source));
        $bytes = (string) $disk->get($source);
        $ext = match (true) {
            $mime === 'image/png' => 'png',
            $mime === 'image/jpeg' => 'jpg',
            str_starts_with($mime, 'image/') => 'jpg',
            default => strtolower(pathinfo($source, PATHINFO_EXTENSION)) ?: 'mp4',
        };

        if (str_starts_with($mime, 'image/') && ! in_array($mime, ['image/png', 'image/jpeg'], true)) {
            $image = function_exists('imagecreatefromstring') ? @imagecreatefromstring($bytes) : false;

            if ($image === false) {
                return;
            }

            ob_start();
            imagejpeg($image, null, 88);
            $bytes = (string) ob_get_clean();
            imagedestroy($image);
        }

        $path = 'reviews/'.$review->tenant_id.'/'.Str::uuid().'.'.$ext;
        $disk->put($path, $bytes);
        $review->forceFill(['path' => $path, 'original_name' => 'review-'.$review->getKey().'.'.$ext])->save();
    }

    /** The buyer's yes or no to the permission request, when it is the message right after that request. */
    private function permissionAnswer(Lead $lead, WaMessage $message): bool
    {
        $text = trim((string) $message->body);

        if ($message->type !== 'text' || $text === '') {
            return false;
        }

        $asked = CustomerReview::query()->where('lead_id', $lead->getKey())->where('permission', 'requested')->whereNotNull('permission_message_id')->get();

        if ($asked->isEmpty()) {
            return false;
        }

        $lastOut = WaMessage::query()->where('conversation_id', $message->conversation_id)->where('direction', 'out')
            ->where('id', '<', $message->getKey())->max('id');
        $answering = $asked->filter(fn (CustomerReview $r) => (int) $r->permission_message_id === (int) $lastOut);
        $answer = match (true) {
            preg_match(self::NO, $text) === 1 => 'declined',
            preg_match(self::YES, $text) === 1 => 'granted',
            default => null,
        };

        if ($answering->isEmpty() || $answer === null) {
            return false;
        }

        foreach ($answering as $review) {
            $review->forceFill(['permission' => $answer, 'permission_at' => now()])->save();
        }

        $lead->activities()->create(['type' => 'review_permission',
            'body' => $answer === 'granted' ? 'Pembeli mengizinkan reviewnya ditampilkan ("'.Str::limit($text, 60).'")' : 'Pembeli tidak mengizinkan reviewnya ditampilkan ("'.Str::limit($text, 60).'")',
            'meta' => ['review_ids' => $answering->modelKeys(), 'message_id' => $message->getKey()]]);

        return true;
    }
}
