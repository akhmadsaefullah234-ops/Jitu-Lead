<?php

namespace App\Store\Affiliates;

use App\Models\AffiliateProgram;
use App\Models\Property;

/**
 * The owner's numbers of the affiliate programme (Prompt AY), read from affiliate_programs.settings. Nothing here
 * pays from a number in the code: until the owner saves the settings once (configured_at) every amount reads 0 and
 * the programme cannot be switched on. PROPOSAL is only what the settings form offers the first time.
 */
final class ProgramSettings
{
    /**
     * The proposal of Prompt AY, offered in the form until the owner saves. Commission per product is matched by
     * name: "tas" -> 25.000, "capra" -> 15.000.
     */
    public const PROPOSAL = [
        'product_hints' => ['tas' => 25000, 'capra' => 15000],
        'tiers' => [
            ['name' => 'Starter', 'min' => 0, 'extra' => 0],
            ['name' => 'Silver', 'min' => 10, 'extra' => 3000],
            ['name' => 'Gold', 'min' => 30, 'extra' => 6000],
            ['name' => 'Platinum', 'min' => 75, 'extra' => 10000],
        ],
        'first_sale_bonus' => 20000,
        'monthly_bonus_packages' => 50,
        'monthly_bonus_amount' => 250000,
        'buyer_discount' => 10000,
        'min_payout' => 50000,
        'hold_days' => 7,
        'sample_after' => 3,
        'payout_day' => 'Jumat',
        'captions' => "Tas badminton yang muat 2 raket + sepatu, rapi dan kuat. Pesan lewat tautan ini, ada potongan untukmu: {link}\n\nLagi cari perlengkapan badminton? Cek di sini, bisa COD: {link}",
    ];

    /** @var array<string, mixed> */
    private array $values;

    public function __construct(private AffiliateProgram $program)
    {
        $this->values = (array) $program->settings;
    }

    public function configured(): bool
    {
        return $this->program->configured_at !== null;
    }

    /** @return array<int, int> property id => commission per package */
    public function commissions(): array
    {
        if (! $this->configured()) {
            return [];
        }

        $out = [];

        foreach ((array) ($this->values['commissions'] ?? []) as $row) {
            if (is_array($row) && (int) ($row['property_id'] ?? 0) > 0 && (int) ($row['amount'] ?? 0) > 0) {
                $out[(int) $row['property_id']] = (int) $row['amount'];
            }
        }

        return $out;
    }

    public function commissionFor(int $propertyId): int
    {
        return $this->commissions()[$propertyId] ?? 0;
    }

    /** @return list<array{name: string, min: int, extra: int}> lowest first; the first starts at 0 */
    public function tiers(): array
    {
        $tiers = $this->configured() ? self::cleanTiers((array) ($this->values['tiers'] ?? [])) : [];

        return $tiers === [] ? [['name' => 'Starter', 'min' => 0, 'extra' => 0]] : $tiers;
    }

    /** @param  list<array<string, mixed>>  $tiers */
    public static function cleanTiers(array $tiers): array
    {
        $tiers = array_values(array_filter(array_map(fn ($t) => is_array($t) && filled($t['name'] ?? null) ? [
            'name' => mb_substr(trim((string) $t['name']), 0, 30), 'min' => max(0, (int) ($t['min'] ?? 0)), 'extra' => max(0, (int) ($t['extra'] ?? 0)),
        ] : null, $tiers)));
        usort($tiers, fn ($a, $b) => $a['min'] <=> $b['min']);

        return $tiers;
    }

    /** The tier reached with this many packages delivered in a month. */
    public function tierIndex(int $packages): int
    {
        $index = 0;

        foreach ($this->tiers() as $i => $tier) {
            if ($packages >= $tier['min']) {
                $index = $i;
            }
        }

        return $index;
    }

    /** @return array{name: string, min: int, extra: int} */
    public function tier(int $packages): array
    {
        return $this->tiers()[$this->tierIndex($packages)];
    }

    /** @return ?array{name: string, min: int, extra: int} the next tier, or null at the top */
    public function nextTier(int $packages): ?array
    {
        return $this->tiers()[$this->tierIndex($packages) + 1] ?? null;
    }

    /** @return array{tiers: list<array{name: string, min: int, extra: int}>} what an order's commission keeps from today's settings */
    public function snapshot(): array
    {
        return ['tiers' => $this->tiers()];
    }

    public function firstSaleBonus(): int
    {
        return $this->int('first_sale_bonus');
    }

    public function monthlyBonusPackages(): int
    {
        return $this->int('monthly_bonus_packages');
    }

    public function monthlyBonusAmount(): int
    {
        return $this->monthlyBonusPackages() > 0 ? $this->int('monthly_bonus_amount') : 0;
    }

    /** The buyer's discount through an affiliate link (0 = off). Lowers the price, never the commission. */
    public function buyerDiscount(): int
    {
        return $this->int('buyer_discount');
    }

    public function minPayout(): int
    {
        return $this->int('min_payout');
    }

    public function holdDays(): int
    {
        return $this->configured() ? max(0, min(60, (int) ($this->values['hold_days'] ?? 7))) : 7;
    }

    public function sampleAfter(): int
    {
        return $this->int('sample_after');
    }

    public function payoutDay(): string
    {
        return $this->configured() && filled($this->values['payout_day'] ?? null) ? mb_substr((string) $this->values['payout_day'], 0, 20) : 'Jumat';
    }

    /** @return list<string> example captions; {link} is the affiliate's own link */
    public function captions(): array
    {
        if (! $this->configured()) {
            return [];
        }

        return array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/', (string) ($this->values['captions'] ?? '')) ?: [])));
    }

    /** Days a link stays the one that counts (last link clicked wins). */
    public static function attributionDays(): int
    {
        return max(1, (int) config('store.affiliates.attribution_days', 30));
    }

    /** @return array<string, mixed> the form's first values: the owner's, or the proposal while nothing was saved */
    public function formState(): array
    {
        if ($this->configured()) {
            return $this->values + ['enabled' => $this->program->enabled, 'manual_approval' => $this->program->manual_approval];
        }

        $commissions = [];

        foreach (Property::query()->where('store_visible', true)->orderBy('name')->get(['id', 'name']) as $product) {
            foreach (self::PROPOSAL['product_hints'] as $word => $amount) {
                if (str_contains(mb_strtolower($product->name), $word)) {
                    $commissions[] = ['property_id' => $product->getKey(), 'amount' => $amount];

                    break;
                }
            }
        }

        return ['commissions' => $commissions] + array_diff_key(self::PROPOSAL, ['product_hints' => true]) + ['enabled' => false, 'manual_approval' => false];
    }

    private function int(string $key): int
    {
        return $this->configured() ? max(0, (int) ($this->values[$key] ?? 0)) : 0;
    }
}
