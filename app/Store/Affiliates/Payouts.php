<?php

namespace App\Store\Affiliates;

use App\Models\Affiliate;
use App\Models\AffiliateCommission;
use App\Models\AffiliatePayout;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Manual payouts (Prompt AY). The owner transfers by hand (no automatic transfer), then marks the affiliate paid:
 * every approved line at that moment becomes paid under one payout. Under the minimum, the approved amount waits for
 * a later week.
 */
final class Payouts
{
    /** @return Collection<int, array{affiliate: Affiliate, amount: int, lines: int}> affiliates whose approved amount reached the minimum */
    public static function ready(ProgramSettings $settings): Collection
    {
        $sums = AffiliateCommission::query()->where('status', AffiliateCommission::APPROVED)
            ->groupBy('affiliate_id')->get(['affiliate_id', DB::raw('sum(amount) as total'), DB::raw('count(*) as lines')]);
        $affiliates = Affiliate::query()->whereIn('id', $sums->pluck('affiliate_id'))->get()->keyBy('id');

        return $sums->filter(fn ($s) => (int) $s->total > 0 && (int) $s->total >= max(1, $settings->minPayout()) && $affiliates->has($s->affiliate_id))
            ->map(fn ($s) => ['affiliate' => $affiliates[$s->affiliate_id], 'amount' => (int) $s->total, 'lines' => (int) $s->lines])
            ->sortByDesc('amount')->values();
    }

    /** Marks every approved line of the affiliate paid; null when there was nothing to pay. */
    public static function markPaid(Affiliate $affiliate, Carbon $paidOn, ?string $note, ?User $by): ?AffiliatePayout
    {
        return DB::transaction(function () use ($affiliate, $paidOn, $note, $by) {
            $lines = AffiliateCommission::query()->where('affiliate_id', $affiliate->getKey())->where('status', AffiliateCommission::APPROVED)->lockForUpdate()->get();

            if ($lines->isEmpty()) {
                return null;
            }

            $payout = $affiliate->payouts()->create([
                'amount' => (int) $lines->sum('amount'), 'paid_on' => $paidOn->toDateString(), 'note' => filled($note) ? mb_substr(trim($note), 0, 300) : null, 'paid_by' => $by?->getKey(),
            ]);
            AffiliateCommission::query()->whereKey($lines->modelKeys())->update(['status' => AffiliateCommission::PAID, 'affiliate_payout_id' => $payout->getKey()]);

            return $payout;
        });
    }
}
