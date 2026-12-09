<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Store\Affiliates\OfferSettings;
use App\Store\Affiliates\ProgramSettings;
use App\Store\PageCache;
use Illuminate\Database\Eloquent\Model;

/**
 * An agency's affiliate programme (Prompt AY, "Quicker Partner"). One per agency, off by default. Every amount
 * (commission per product, tiers, bonuses, buyer discount, minimum payout, holding days) is the owner's: nothing is
 * paid from a number in the code, and the switch refuses to turn on before the owner saved the amounts once
 * (configured_at). See App\Store\Affiliates\ProgramSettings.
 */
class AffiliateProgram extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['enabled' => false, 'manual_approval' => false];

    protected static function booted(): void
    {
        // The footer link, the privacy text and /afiliasi follow the programme: every cached store page is renewed.
        static::saved(fn (AffiliateProgram $program) => PageCache::bump($program->tenant_id));
    }

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'manual_approval' => 'boolean', 'settings' => 'array', 'offer' => 'array', 'configured_at' => 'datetime'];
    }

    public function settings(): ProgramSettings
    {
        return new ProgramSettings($this);
    }

    /** Prompt BA: offering the programme to buyers whose parcel arrived (off by default). */
    public function offer(): OfferSettings
    {
        return OfferSettings::of($this);
    }

    /** The programme of the current tenant (a new, unsaved one when the agency never opened the settings). */
    public static function current(): self
    {
        return static::query()->first() ?? new static;
    }

    /** On for the current tenant: switched on, amounts saved, and the store itself on. */
    public static function live(): ?self
    {
        $program = static::query()->first();

        return $program !== null && $program->enabled && $program->configured_at !== null && (bool) Store::current()?->enabled ? $program : null;
    }
}
