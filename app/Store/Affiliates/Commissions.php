<?php

namespace App\Store\Affiliates;

use App\Models\Affiliate;
use App\Models\AffiliateCommission;
use App\Models\AffiliateProgram;
use App\Models\Shipment;
use App\Models\StockReservation;
use App\Models\StoreOrder;
use App\Shipping\Carriers\ShipmentStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Moves affiliate commissions along (Prompt AY), from what the CRM already knows about the order. Runs every hour
 * (affiliates:settle) inside each agency with a programme.
 *
 * - The store order was cancelled -> void ("pesanan batal").
 * - The order's parcel failed delivery, is coming back or came back, or its stock came back as a return -> void.
 * - The parcel was DELIVERED: the line records when (its month counts for the tier); once the holding days for
 *   returns have passed it is approved ("sah").
 * - Approved lines bring the month's tier extra (never taken back), the first-sale bonus and the monthly bonus, each
 *   as its own line. Paid lines are never touched.
 */
final class Commissions
{
    /** @return array{approved: int, void: int, bonuses: int} */
    public function settle(): array
    {
        $program = AffiliateProgram::query()->first();

        if ($program === null || $program->configured_at === null) {
            return ['approved' => 0, 'void' => 0, 'bonuses' => 0];
        }

        $settings = $program->settings();
        $counts = ['approved' => 0, 'void' => 0, 'bonuses' => 0];
        $touched = [];

        AffiliateCommission::query()->where('type', AffiliateCommission::ORDER)->where('status', AffiliateCommission::PENDING)
            ->with('order')->orderBy('id')->chunkById(200, function ($lines) use ($settings, &$counts, &$touched) {
                foreach ($lines as $line) {
                    $result = $this->settleLine($line, $settings);

                    if ($result !== null) {
                        $counts[$result]++;
                        $touched[$line->affiliate_id] = true;
                    }
                }
            });

        // Bonuses are checked for every affiliate with approved lines, so a change of the settings is picked up too.
        $affiliates = array_unique([...array_keys($touched), ...AffiliateCommission::query()->where('type', AffiliateCommission::ORDER)
            ->where('status', AffiliateCommission::APPROVED)->where('approved_at', '>=', now()->subDays(40))->distinct()->pluck('affiliate_id')->all()]);

        foreach ($affiliates as $id) {
            if (($affiliate = Affiliate::query()->find($id)) !== null) {
                $counts['bonuses'] += $this->topUp($affiliate, $settings);
            }
        }

        return $counts;
    }

    /** @return ?string 'approved', 'void', or null when nothing changed */
    public function settleLine(AffiliateCommission $line, ProgramSettings $settings): ?string
    {
        $order = $line->order;

        if ($order === null || $order->status === StoreOrder::CANCELLED) {
            return $this->void($line, 'Pesanan batal');
        }

        if ($order->reservation()->where('status', StockReservation::RETURNED)->exists()) {
            return $this->void($line, 'Retur');
        }

        $shipment = self::shipment($order);

        if ($shipment === null) {
            return null;
        }

        if (in_array($shipment->status, Shipment::DELIVERY_PROBLEM, true)) {
            return $this->void($line, $shipment->status === ShipmentStatus::DELIVERY_FAILED ? 'Paket gagal antar' : 'Retur');
        }

        if ($shipment->status !== ShipmentStatus::DELIVERED) {
            return null;
        }

        $delivered = $line->delivered_at ?? $shipment->final_at ?? now();

        if ($line->delivered_at === null) {
            $line->forceFill(['delivered_at' => $delivered, 'month' => $delivered->timezone(config('app.timezone'))->format('Y-m')])->save();
        }

        if ($delivered->copy()->addDays($settings->holdDays())->isFuture()) {
            return null;
        }

        $line->forceFill(['status' => AffiliateCommission::APPROVED, 'approved_at' => now()])->save();

        return 'approved';
    }

    /**
     * The order's parcel: the first live shipment of its lead made after the order and before the lead's next
     * store order (as "Pesanan saya" reads it).
     */
    public static function shipment(StoreOrder $order): ?Shipment
    {
        if ($order->lead_id === null) {
            return null;
        }

        $next = StoreOrder::query()->where('lead_id', $order->lead_id)->where('id', '>', $order->getKey())->orderBy('id')->value('created_at');

        return Shipment::query()->where('lead_id', $order->lead_id)->where('created_at', '>=', $order->created_at)
            ->when($next, fn ($q) => $q->where('created_at', '<', $next))
            ->where('state', '!=', Shipment::CANCELLED)->orderBy('id')->first();
    }

    /** The tier extras of the months with approved lines, the first-sale bonus, and the monthly bonus. */
    public function topUp(Affiliate $affiliate, ProgramSettings $settings): int
    {
        return DB::transaction(function () use ($affiliate, $settings) {
            Affiliate::query()->whereKey($affiliate->getKey())->lockForUpdate()->first();
            $added = 0;
            $lines = AffiliateCommission::query()->where('affiliate_id', $affiliate->getKey())->get();
            $orders = $lines->where('type', AffiliateCommission::ORDER);
            $earned = $orders->whereIn('status', [AffiliateCommission::APPROVED, AffiliateCommission::PAID]);

            foreach ($earned->pluck('month')->filter()->unique() as $month) {
                // Delivered packages of the month (still in the holding days too) set the tier; only earned ones pay it.
                $count = (int) $orders->where('month', $month)->where('status', '!=', AffiliateCommission::VOID)->sum('packages');
                $target = $earned->where('month', $month)->sum(fn (AffiliateCommission $l) => $l->packages * self::extra((array) $l->rules, $count));
                $have = (int) $lines->where('type', AffiliateCommission::TIER)->where('month', $month)->where('status', '!=', AffiliateCommission::VOID)->sum('amount');

                if ($target > $have) {
                    $this->bonus($affiliate, AffiliateCommission::TIER, $target - $have, $month);
                    $added++;
                }

                $paidPackages = (int) $earned->where('month', $month)->sum('packages');

                if ($settings->monthlyBonusAmount() > 0 && $paidPackages >= $settings->monthlyBonusPackages()
                    && $lines->where('type', AffiliateCommission::MONTHLY)->where('month', $month)->isEmpty()) {
                    $this->bonus($affiliate, AffiliateCommission::MONTHLY, $settings->monthlyBonusAmount(), $month);
                    $added++;
                }
            }

            if ($earned->isNotEmpty() && $settings->firstSaleBonus() > 0 && $lines->where('type', AffiliateCommission::FIRST_SALE)->isEmpty()) {
                $this->bonus($affiliate, AffiliateCommission::FIRST_SALE, $settings->firstSaleBonus(), $earned->sortBy('approved_at')->first()->month);
                $added++;
            }

            return $added;
        });
    }

    /** The extra per package for a month with $count packages, by the tiers frozen on the line. */
    public static function extra(array $rules, int $count): int
    {
        $extra = 0;

        foreach (ProgramSettings::cleanTiers((array) ($rules['tiers'] ?? [])) as $tier) {
            if ($count >= $tier['min']) {
                $extra = $tier['extra'];
            }
        }

        return $extra;
    }

    private function bonus(Affiliate $affiliate, string $type, int $amount, ?string $month): void
    {
        $affiliate->commissions()->create(['type' => $type, 'status' => AffiliateCommission::APPROVED, 'amount' => $amount, 'month' => $month, 'approved_at' => now()]);
    }

    private function void(AffiliateCommission $line, string $why): string
    {
        $line->forceFill(['status' => AffiliateCommission::VOID, 'void_reason' => $why])->save();

        return 'void';
    }

    /** The calendar month (Y-m, the app's time zone) of a date. */
    public static function month(?Carbon $at = null): string
    {
        return ($at ?? now())->copy()->timezone(config('app.timezone'))->format('Y-m');
    }
}
