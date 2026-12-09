<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Store\PageCache;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A buyer's review of a product (Prompt AG, App\Reviews). Never sent until an admin approved it (status) and the
 * buyer allowed it (permission); see scopeSendable. Its file lives on the private disk under reviews/{tenant}/.
 */
#[Fillable(['lead_id', 'property_id', 'variant', 'kind', 'path', 'original_name', 'quote', 'message_ids', 'source', 'status',
    'approved_by', 'approved_at', 'permission', 'permission_at', 'permission_message_id', 'created_by'])]
class CustomerReview extends Model
{
    use BelongsToTenant;

    public const PHOTO = 'photo';

    public const VIDEO = 'video';

    public const QUOTE = 'quote';

    public const CHAT = 'chat';

    public const KINDS = [self::PHOTO => 'Foto', self::VIDEO => 'Video', self::QUOTE => 'Kutipan teks', self::CHAT => 'Gambar chat'];

    public const CANDIDATE = 'candidate';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const STATUSES = [self::CANDIDATE => 'Kandidat', self::APPROVED => 'Disetujui', self::REJECTED => 'Ditolak'];

    public const SOURCES = ['auto' => 'Otomatis dari chat', 'inbox' => 'Dari Inbox', 'upload' => 'Unggah manual'];

    public const PERMISSIONS = ['none' => 'Belum diminta', 'requested' => 'Menunggu jawaban', 'granted' => 'Diizinkan', 'declined' => 'Ditolak pembeli', 'revoked' => 'Dicabut'];

    protected function casts(): array
    {
        return ['message_ids' => 'array', 'approved_at' => 'datetime', 'permission_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Approved and allowed reviews are on the store's product pages (Prompt AW): any change renders them again.
        static::saved(fn (self $review) => PageCache::bump($review->tenant_id));
        static::deleted(function (self $review) {
            PageCache::bump($review->tenant_id);

            if ($review->path) {
                Storage::disk('local')->delete($review->path);
            }
        });
    }

    /** Approved by an admin and allowed by the buyer: the only reviews anyone may send. */
    public function scopeSendable(Builder $query): void
    {
        $query->where('status', self::APPROVED)->where('permission', 'granted');
    }

    public function isSendable(): bool
    {
        return $this->status === self::APPROVED && $this->permission === 'granted';
    }

    /** A picture the system can send in a chat (a video is downloaded and sent by hand: the gateway sends no video). */
    public function sendsAsFile(): bool
    {
        return in_array($this->kind, [self::PHOTO, self::CHAT], true) && filled($this->path);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function label(): string
    {
        return trim(implode(' · ', array_filter([self::KINDS[$this->kind] ?? $this->kind, $this->product?->name, $this->variant])));
    }
}
