<?php

namespace Modules\Reports\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard figures (P20 tasks 3 and 4). Every money figure is per currency, never summed across currencies
 * (D-M14, D-151). The admin dashboard is cached briefly; the marketer dashboard is the marketer's own data only.
 */
class DashboardService
{
    /** Orders that count as sales: confirmed onwards, not cancelled or refused. */
    public const SALE_STATUSES = ['confirmed', 'preparing', 'shipped', 'delivered'];

    public const CACHE_SECONDS = 60;

    /** @return array<string, mixed> */
    public function admin(CarbonInterface $from, CarbonInterface $to): array
    {
        $key = 'dashboard:admin:'.$from->toDateString().':'.$to->toDateString();

        return Cache::remember($key, self::CACHE_SECONDS, function () use ($from, $to): array {
            $orders = DB::table('orders')->whereBetween('placed_at', [$from, $to]);

            $sales = (clone $orders)->whereIn('status', self::SALE_STATUSES)->groupBy('currency')->orderBy('currency')
                ->get([DB::raw('currency'), DB::raw('COUNT(*) as orders'), DB::raw('SUM(grand_total) as total'), DB::raw('SUM(items_subtotal) as items'), DB::raw('SUM(delivery_fee) as delivery')]);

            // Commissions on delivered sales in the period, by order currency (the commission currency).
            $commissions = DB::table('commissions as c')->join('order_items as oi', 'oi.id', '=', 'c.order_item_id')
                ->join('orders as o', 'o.id', '=', 'oi.order_id')->where('o.status', 'delivered')->whereBetween('o.placed_at', [$from, $to])
                ->whereNotIn('c.status', ['cancelled', 'reversed'])->groupBy('c.currency')->selectRaw('SUM(c.net_amount) as v, c.currency as k')->pluck('v', 'k');
            $delivered = (clone $orders)->where('status', 'delivered')->groupBy('currency')->selectRaw('SUM(items_subtotal - discount_amount) as v, currency as k')->pluck('v', 'k');

            $earnings = [];
            foreach ($delivered as $currency => $items) {
                $earnings[] = [
                    'currency' => $currency,
                    'delivered_items' => self::money($items),
                    'commissions' => self::money($commissions[$currency] ?? 0),
                    'net_after_commissions' => self::money(bcsub((string) $items, (string) ($commissions[$currency] ?? '0'), 2)),
                ];
            }

            $pending = DB::table('commissions')->whereIn('status', ['pending', 'approved'])->groupBy('currency')->orderBy('currency')
                ->get([DB::raw('currency'), DB::raw('COUNT(*) as count'), DB::raw('SUM(net_amount) as total')]);
            $payouts = DB::table('payout_requests')->where('status', 'processing')->groupBy('wallet_currency')->orderBy('wallet_currency')
                ->get([DB::raw('wallet_currency as currency'), DB::raw('COUNT(*) as count'), DB::raw('SUM(gross_amount) as total')]);

            $chart = (clone $orders)->whereIn('status', self::SALE_STATUSES)
                ->groupBy(DB::raw('DATE(placed_at)'), 'currency')->orderBy(DB::raw('DATE(placed_at)'))->orderBy('currency')
                ->get([DB::raw('DATE(placed_at) as day'), DB::raw('currency'), DB::raw('COUNT(*) as orders'), DB::raw('SUM(grand_total) as total')]);

            return [
                'period' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
                'sales' => $sales->map(fn (object $r): array => [
                    'currency' => $r->currency, 'orders' => (int) $r->orders, 'total' => self::money($r->total),
                    'items' => self::money($r->items), 'delivery_fees' => self::money($r->delivery),
                ])->all(),
                'orders_by_status' => (clone $orders)->groupBy('status')->orderBy('status')->selectRaw('COUNT(*) as v, status as k')->pluck('v', 'k')->map(fn ($n) => (int) $n)->all(),
                'customers' => [
                    'total' => $this->customers()->count(),
                    'new' => $this->customers()->whereBetween('users.created_at', [$from, $to])->count(),
                ],
                'marketers' => DB::table('reseller_profiles')->groupBy('status')->selectRaw('COUNT(*) as v, status as k')->pluck('v', 'k')->map(fn ($n) => (int) $n)->all(),
                'active_products' => DB::table('products')->where('status', 'active')->count(),
                // No product cost is stored, so this is not a profit: delivered item sales minus their commissions.
                'earnings' => $earnings,
                'pending_commissions' => $pending->map(fn (object $r): array => ['currency' => $r->currency, 'count' => (int) $r->count, 'total' => self::money($r->total)])->all(),
                'new_payout_requests' => $payouts->map(fn (object $r): array => ['currency' => $r->currency, 'count' => (int) $r->count, 'total' => self::money($r->total)])->all(),
                'sales_chart' => $chart->map(fn (object $r): array => ['day' => (string) $r->day, 'currency' => $r->currency, 'orders' => (int) $r->orders, 'total' => self::money($r->total)])->all(),
                'cached_for_seconds' => self::CACHE_SECONDS,
            ];
        });
    }

    /**
     * The marketer's own marketing figures (D-157): clicks, attributed orders, commissions by status and the wallet,
     * per currency. No sales totals or sale profits, and no customer data (D-35, D-50).
     *
     * @return array<string, mixed>
     */
    public function marketer(int $profileId, CarbonInterface $from, CarbonInterface $to): array
    {
        $links = DB::table('referral_links')->where('reseller_profile_id', $profileId);
        $clicks = DB::table('referral_clicks as k')->join('referral_links as l', 'l.id', '=', 'k.referral_link_id')
            ->where('l.reseller_profile_id', $profileId)->whereBetween('k.created_at', [$from, $to]);

        $commissions = DB::table('commissions as c')->join('order_items as oi', 'oi.id', '=', 'c.order_item_id')
            ->where('c.reseller_profile_id', $profileId)->whereBetween('c.pending_at', [$from, $to]);

        $byStatus = (clone $commissions)->groupBy('c.currency', 'c.status')->orderBy('c.currency')->orderBy('c.status')
            ->get([DB::raw('c.currency as currency'), DB::raw('c.status as status'), DB::raw('COUNT(*) as count'), DB::raw('SUM(c.net_amount) as total')]);
        $orders = (clone $commissions)->groupBy('c.currency')->selectRaw('COUNT(DISTINCT oi.order_id) as v, c.currency as k')->pluck('v', 'k');

        $currencies = [];
        foreach ($byStatus as $row) {
            $currencies[$row->currency]['currency'] = $row->currency;
            $currencies[$row->currency]['attributed_orders'] = (int) ($orders[$row->currency] ?? 0);
            $currencies[$row->currency]['commissions'][$row->status] = ['count' => (int) $row->count, 'total' => self::money($row->total)];
        }
        $wallets = DB::table('reseller_wallets')->where('reseller_profile_id', $profileId)->orderBy('currency')
            ->get(['currency', 'pending_balance', 'approved_balance', 'available_balance', 'reserved_balance']);
        foreach ($wallets as $w) {
            $currencies[$w->currency]['currency'] = $w->currency;
            $currencies[$w->currency]['attributed_orders'] ??= 0;
            $currencies[$w->currency]['commissions'] ??= [];
            $currencies[$w->currency]['wallet'] = [
                'pending' => self::money($w->pending_balance), 'approved' => self::money($w->approved_balance),
                'available' => self::money($w->available_balance), 'reserved' => self::money($w->reserved_balance),
            ];
        }
        ksort($currencies);

        return [
            'period' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
            'links' => (clone $links)->count(),
            'clicks' => [
                'total' => (clone $clicks)->count(),
                'qualified' => (clone $clicks)->where('k.is_qualified', true)->count(),
            ],
            'currencies' => array_values(array_map(fn (array $c): array => $c + ['wallet' => null], $currencies)),
        ];
    }

    private function customers(): Builder
    {
        return DB::table('users')->whereExists(fn ($q) => $q->selectRaw('1')->from('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->whereColumn('user_roles.user_id', 'users.id')->where('roles.code', 'customer'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')
                ->whereColumn('user_roles.user_id', 'users.id')->whereNotIn('roles.code', ['customer', 'reseller']));
    }

    private static function money(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }
}
