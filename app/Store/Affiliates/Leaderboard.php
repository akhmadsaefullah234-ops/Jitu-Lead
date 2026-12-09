<?php

namespace App\Store\Affiliates;

use App\Models\Affiliate;
use App\Models\AffiliateCommission;
use Illuminate\Support\Facades\DB;

/**
 * The monthly leaderboard (Prompt AY): nickname and packages delivered this calendar month, nothing else (no real
 * name, no amounts, no buyers). Only active affiliates with at least one package.
 */
final class Leaderboard
{
    /** @return list<array{rank: int, nickname: string, packages: int}> */
    public static function month(?string $month = null): array
    {
        $rows = AffiliateCommission::query()
            ->join('affiliates', 'affiliates.id', '=', 'affiliate_commissions.affiliate_id')
            ->where('affiliate_commissions.type', AffiliateCommission::ORDER)
            ->where('affiliate_commissions.status', '!=', AffiliateCommission::VOID)
            ->where('affiliate_commissions.month', $month ?? Commissions::month())
            ->where('affiliates.status', Affiliate::ACTIVE)
            ->groupBy('affiliates.id', 'affiliates.nickname')
            ->orderByDesc(DB::raw('sum(affiliate_commissions.packages)'))->orderBy('affiliates.id')
            ->limit(max(1, (int) config('store.affiliates.leaderboard', 10)))
            ->get(['affiliates.nickname', DB::raw('sum(affiliate_commissions.packages) as packages')]);

        return $rows->values()->map(fn ($r, $i) => ['rank' => $i + 1, 'nickname' => (string) $r->nickname, 'packages' => (int) $r->packages])->all();
    }
}
