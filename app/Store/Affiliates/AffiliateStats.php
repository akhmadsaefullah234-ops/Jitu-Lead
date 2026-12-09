<?php

namespace App\Store\Affiliates;

use App\Models\Affiliate;
use App\Models\AffiliateCommission;

/**
 * The numbers of one affiliate (Prompt AY), for the affiliate's dashboard and the owner's list: clicks, orders,
 * packages delivered, commission pending / approved / paid, this month's tier and how many packages to the next.
 * Counts only: never a buyer's name, number or address.
 */
final class AffiliateStats
{
    /**
     * @return array{clicks: int, orders: int, delivered: int, void: int, pending: int, approved: int, paid: int, month_packages: int,
     *               tier: array{name: string, min: int, extra: int}, next: ?array{name: string, min: int, extra: int}, to_next: ?int,
     *               earned_orders: int, sample_due: bool}
     */
    public static function of(Affiliate $affiliate, ProgramSettings $settings): array
    {
        $lines = AffiliateCommission::query()->where('affiliate_id', $affiliate->getKey())->get(['type', 'status', 'amount', 'packages', 'month', 'delivered_at']);
        $orders = $lines->where('type', AffiliateCommission::ORDER);
        $month = Commissions::month();
        $monthPackages = (int) $orders->where('month', $month)->where('status', '!=', AffiliateCommission::VOID)->sum('packages');
        $next = $settings->nextTier($monthPackages);
        $earnedOrders = $orders->whereIn('status', [AffiliateCommission::APPROVED, AffiliateCommission::PAID])->count();

        return [
            'clicks' => $affiliate->clicks()->count(),
            // Orders through the link (a refused self-referral is not one; a later cancellation still was an order).
            'orders' => AffiliateCommission::query()->where('affiliate_id', $affiliate->getKey())->where('type', AffiliateCommission::ORDER)
                ->where(fn ($q) => $q->whereNull('void_reason')->orWhere('void_reason', 'not like', 'Rujuk diri sendiri%'))->count(),
            'delivered' => (int) $orders->whereNotNull('delivered_at')->where('status', '!=', AffiliateCommission::VOID)->sum('packages'),
            'void' => $orders->where('status', AffiliateCommission::VOID)->count(),
            'pending' => (int) $lines->where('status', AffiliateCommission::PENDING)->sum('amount'),
            'approved' => (int) $lines->where('status', AffiliateCommission::APPROVED)->sum('amount'),
            'paid' => (int) $lines->where('status', AffiliateCommission::PAID)->sum('amount'),
            'month_packages' => $monthPackages,
            'tier' => $settings->tier($monthPackages),
            'next' => $next,
            'to_next' => $next === null ? null : max(0, $next['min'] - $monthPackages),
            'earned_orders' => $earnedOrders,
            'sample_due' => $settings->sampleAfter() > 0 && $earnedOrders >= $settings->sampleAfter() && $affiliate->sample_sent_at === null,
        ];
    }
}
