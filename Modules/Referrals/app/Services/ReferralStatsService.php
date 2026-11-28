<?php

namespace Modules\Referrals\Services;

use Illuminate\Support\Facades\DB;
use Modules\Referrals\Enums\ReferralAttributionStatus;
use Modules\Referrals\Models\ReferralLink;
use Modules\Resellers\Models\ResellerProfile;

/**
 * Click and attribution statistics (P12). Counts only: no visitor, customer or device data is ever returned (D-35).
 * Orders and commissions are filled by P13 and P16; until then they are 0 and empty.
 */
class ReferralStatsService
{
    /** @return array<string, mixed> */
    public function forLink(ReferralLink $link, int $days = 30): array
    {
        $since = now()->subDays($days)->startOfDay();

        $totals = DB::table('referral_clicks')
            ->where('referral_link_id', $link->id)
            ->selectRaw('COUNT(*) AS requests, SUM(is_qualified) AS qualified, SUM(is_bot) AS bots, SUM(is_duplicate) AS duplicates')
            ->first();

        $daily = DB::table('referral_clicks')
            ->where('referral_link_id', $link->id)
            ->where('is_qualified', true)
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) AS day, COUNT(*) AS clicks')
            ->groupBy('day')->orderBy('day')
            ->get()
            ->map(fn (object $r) => ['date' => (string) $r->day, 'clicks' => (int) $r->clicks])
            ->all();

        $sources = DB::table('referral_clicks')
            ->where('referral_link_id', $link->id)
            ->where('is_qualified', true)
            ->selectRaw('COALESCE(source_platform, event_type) AS source, COUNT(*) AS clicks')
            ->groupBy('source')->orderByDesc('clicks')
            ->get()
            ->map(fn (object $r) => ['source' => (string) $r->source, 'clicks' => (int) $r->clicks])
            ->all();

        return [
            'clicks' => (int) ($totals->qualified ?? 0),
            'requests' => (int) ($totals->requests ?? 0),
            'bot_requests' => (int) ($totals->bots ?? 0),
            'duplicate_requests' => (int) ($totals->duplicates ?? 0),
            'active_referrals' => DB::table('referral_attributions')->where('referral_link_id', $link->id)
                ->where('status', ReferralAttributionStatus::Active)->where('expires_at', '>', now())->count(),
            'orders' => $link->orders_count,
            'commissions' => [], // P16: per currency, never summed across currencies.
            'daily' => $daily,
            'sources' => $sources,
            'period_days' => $days,
        ];
    }

    /**
     * "Linked customers" screen (D-35): numbers only.
     *
     * @return array{customers: int, clicks: int, orders: int, completed_orders: int}
     */
    public function linkedCustomers(ResellerProfile $profile): array
    {
        $links = DB::table('referral_links')->where('reseller_profile_id', $profile->id)->pluck('id');

        $buyers = DB::table('referral_attributions')
            ->whereIn('referral_link_id', $links)
            ->selectRaw("COUNT(DISTINCT COALESCE(CONCAT('u', user_id), CONCAT('v', visitor_id))) AS n")
            ->value('n');

        return [
            'customers' => (int) $buyers,
            'clicks' => (int) DB::table('referral_clicks')->whereIn('referral_link_id', $links)->where('is_qualified', true)->count(),
            'orders' => (int) DB::table('referral_links')->whereIn('id', $links)->sum('orders_count'),
            'completed_orders' => 0, // P13/P20
        ];
    }
}
