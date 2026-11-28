<?php

namespace Modules\Reports\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-type Filters array{from: CarbonInterface, to: CarbonInterface, currency?: string|null, category_id?: int|null, reseller_id?: string|null, group_by?: string|null, limit?: int|null}
 * @phpstan-type Result array{rows: list<array<string, mixed>>, totals: array<string, string>}
 *
 * The nine reports (P20 task 2, D-151). All aggregation happens in SQL (no rows loaded into memory) and every
 * money figure is grouped by currency. Filters: period (from/to), currency, category and marketer (user public id).
 */
class ReportService
{
    /** @var list<string> */
    public const REPORTS = ['sales', 'orders', 'affiliate-stats', 'top-products', 'inventory', 'commissions', 'payouts', 'finance', 'cancellations-returns'];

    /**
     * @param  Filters  $f
     * @return Result
     */
    public function run(string $report, array $f): array
    {
        return match ($report) {
            'sales' => $this->sales($f),
            'orders' => $this->orders($f),
            'affiliate-stats' => $this->affiliate($f),
            'top-products' => $this->topProducts($f),
            'inventory' => $this->inventory($f),
            'commissions' => $this->commissions($f),
            'payouts' => $this->payouts($f),
            'finance' => $this->finance($f),
            'cancellations-returns' => $this->cancellations($f),
            default => throw new \InvalidArgumentException("Unknown report {$report}"),
        };
    }

    /**
     * Lines of sold orders (confirmed onwards), filtered.
     *
     * @param  Filters  $f
     */
    private function soldLines(array $f): Builder
    {
        return $this->lines($f)->whereIn('o.status', DashboardService::SALE_STATUSES);
    }

    /**
     * @param  Filters  $f
     */
    private function lines(array $f): Builder
    {
        $q = DB::table('order_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')->join('products as p', 'p.id', '=', 'i.product_id')
            ->whereBetween('o.placed_at', [$f['from'], $f['to']]);
        if (! empty($f['currency'])) {
            $q->where('o.currency', $f['currency']);
        }
        if (! empty($f['category_id'])) {
            $q->where('p.category_id', $f['category_id']);
        }
        if (! empty($f['reseller_id'])) {
            $q->whereExists(fn ($e) => $e->selectRaw('1')->from('referral_attributions as a')
                ->join('referral_links as l', 'l.id', '=', 'a.referral_link_id')->join('reseller_profiles as rp', 'rp.id', '=', 'l.reseller_profile_id')
                ->join('users as u', 'u.id', '=', 'rp.user_id')->whereColumn('a.id', 'i.referral_attribution_id')->where('u.public_id', $f['reseller_id']));
        }

        return $q;
    }

    /**
     * @param  Filters  $f
     * @return Result
     */
    private function sales(array $f): array
    {
        $rows = $this->soldLines($f)->groupBy('o.currency')->orderBy('o.currency')->get([
            DB::raw('o.currency as currency'), DB::raw('COUNT(DISTINCT o.id) as orders'), DB::raw('SUM(i.quantity) as units'),
            DB::raw('SUM(i.line_total) as items_total'), DB::raw('SUM(i.unit_discount * i.quantity) as discounts'),
        ]);
        // Delivery fees belong to the order, so they are shown only without product filters.
        $byOrder = empty($f['category_id']) && empty($f['reseller_id']);
        $delivery = $byOrder ? $this->orderQuery($f)->whereIn('status', DashboardService::SALE_STATUSES)->groupBy('currency')
            ->selectRaw('SUM(delivery_fee) as v, currency as k')->pluck('v', 'k') : collect();

        $out = [];
        $totals = [];
        foreach ($rows as $r) {
            $fees = $byOrder ? self::money($delivery[$r->currency] ?? 0) : null;
            $out[] = [
                'currency' => $r->currency, 'orders' => (int) $r->orders, 'units' => (int) $r->units,
                'items_total' => self::money($r->items_total), 'discounts' => self::money($r->discounts), 'delivery_fees' => $fees,
                'total' => $fees === null ? self::money($r->items_total) : bcadd(self::money($r->items_total), $fees, 2),
                'average_order' => $r->orders > 0 ? bcdiv(self::money($r->items_total), (string) $r->orders, 2) : '0.00',
            ];
            $totals[$r->currency] = end($out)['total'];
        }

        return ['rows' => $out, 'totals' => $totals];
    }

    /**
     * @param  Filters  $f
     */
    private function orderQuery(array $f): Builder
    {
        $q = DB::table('orders')->whereBetween('placed_at', [$f['from'], $f['to']]);
        if (! empty($f['currency'])) {
            $q->where('currency', $f['currency']);
        }

        return $q;
    }

    /**
     * @param  Filters  $f
     * @return Result
     */
    private function orders(array $f): array
    {
        $q = $this->orderQuery($f);
        if (! empty($f['category_id']) || ! empty($f['reseller_id'])) {
            $q->whereIn('id', $this->lines($f)->select('i.order_id'));
        }
        $rows = $q->groupBy('currency', 'status', 'payment_method')->orderBy('currency')->orderBy('status')->orderBy('payment_method')
            ->get(['currency', 'status', 'payment_method', DB::raw('COUNT(*) as orders'), DB::raw('SUM(grand_total) as total')]);

        return ['rows' => $rows->map(fn (object $r): array => [
            'currency' => $r->currency, 'status' => $r->status, 'payment_method' => $r->payment_method,
            'orders' => (int) $r->orders, 'total' => self::money($r->total),
        ])->all(), 'totals' => []];
    }

    /**
     * Marketing performance per marketer and currency (D-151).
     *
     * @param  Filters  $f
     * @return Result
     */
    private function affiliate(array $f): array
    {
        $clicks = DB::table('referral_clicks as k')->join('referral_links as l', 'l.id', '=', 'k.referral_link_id')
            ->whereBetween('k.created_at', [$f['from'], $f['to']])
            ->groupBy('l.reseller_profile_id')
            ->get([DB::raw('l.reseller_profile_id as profile'), DB::raw('COUNT(*) as clicks'), DB::raw('SUM(k.is_qualified) as qualified')])->keyBy('profile');

        $c = DB::table('commissions as c')->join('order_items as i', 'i.id', '=', 'c.order_item_id')->join('products as p', 'p.id', '=', 'i.product_id')
            ->whereBetween('c.pending_at', [$f['from'], $f['to']]);
        if (! empty($f['currency'])) {
            $c->where('c.currency', $f['currency']);
        }
        if (! empty($f['category_id'])) {
            $c->where('p.category_id', $f['category_id']);
        }
        $commissions = $c->groupBy('c.reseller_profile_id', 'c.currency', 'c.status')
            ->get([DB::raw('c.reseller_profile_id as profile'), DB::raw('c.currency as currency'), DB::raw('c.status as status'),
                DB::raw('COUNT(DISTINCT i.order_id) as orders'), DB::raw('SUM(c.net_amount) as total')]);

        $profiles = DB::table('reseller_profiles as rp')->join('users as u', 'u.id', '=', 'rp.user_id')
            ->when(! empty($f['reseller_id']), fn ($q) => $q->where('u.public_id', $f['reseller_id']))
            ->orderBy('rp.id')->get(['rp.id', 'rp.status', 'u.public_id', 'u.name']);

        $out = [];
        foreach ($profiles as $p) {
            $k = $clicks[$p->id] ?? null;
            $mine = $commissions->where('profile', $p->id);
            $currencies = [];
            foreach ($mine as $row) {
                $currencies[$row->currency]['currency'] = $row->currency;
                $currencies[$row->currency]['attributed_orders'] = ($currencies[$row->currency]['attributed_orders'] ?? 0) + (int) $row->orders;
                $currencies[$row->currency]['commissions'][$row->status] = self::money($row->total);
            }
            ksort($currencies);
            $qualified = (int) ($k->qualified ?? 0);
            $orders = array_sum(array_column($currencies, 'attributed_orders'));
            if ($k === null && $currencies === [] && empty($f['reseller_id'])) {
                continue; // no activity in the period
            }
            $out[] = [
                'marketer' => ['id' => $p->public_id, 'name' => $p->name, 'status' => $p->status],
                'clicks' => (int) ($k->clicks ?? 0), 'qualified_clicks' => $qualified,
                'attributed_orders' => $orders,
                'conversion_rate' => $qualified > 0 ? bcdiv((string) ($orders * 100), (string) $qualified, 2) : null,
                'currencies' => array_values($currencies),
            ];
        }

        return ['rows' => $out, 'totals' => []];
    }

    /**
     * @param  Filters  $f
     * @return Result
     */
    private function topProducts(array $f): array
    {
        $rows = $this->soldLines($f)->groupBy('o.currency', 'i.product_id', 'p.public_id', 'p.slug')
            ->orderBy('o.currency')->orderByDesc(DB::raw('SUM(i.quantity)'))->orderBy('i.product_id')
            ->get([DB::raw('o.currency as currency'), DB::raw('p.public_id as product'), DB::raw('p.slug as slug'),
                DB::raw('MAX(i.product_name) as name'), DB::raw('SUM(i.quantity) as units'), DB::raw('SUM(i.line_total) as revenue')]);
        $limit = (int) ($f['limit'] ?? 20);
        $out = [];
        foreach ($rows->groupBy('currency') as $currency => $items) {
            foreach ($items->take($limit) as $r) {
                $out[] = ['currency' => $currency, 'product' => ['id' => $r->product, 'slug' => $r->slug, 'name' => $r->name],
                    'units' => (int) $r->units, 'revenue' => self::money($r->revenue)];
            }
        }

        return ['rows' => $out, 'totals' => []];
    }

    /**
     * Stock per product, no money (inventory.view).
     *
     * @param  Filters  $f
     * @return Result
     */
    private function inventory(array $f): array
    {
        $threshold = (int) config('souqna.inventory.limited_threshold', 5);
        $q = DB::table('products as p')->leftJoin('product_stock as s', 's.product_id', '=', 'p.id')->where('p.status', '!=', 'archived')
            ->when(! empty($f['category_id']), fn ($q) => $q->where('p.category_id', $f['category_id']))
            ->groupBy('p.id', 'p.public_id', 'p.sku', 'p.slug', 'p.status')->orderBy('p.id')
            ->get(['p.public_id', 'p.sku', 'p.slug', 'p.status', DB::raw('COALESCE(SUM(s.quantity_on_hand), 0) as on_hand'), DB::raw('COALESCE(SUM(s.quantity_reserved), 0) as reserved')]);

        return ['rows' => $q->map(function (object $r) use ($threshold): array {
            $available = (int) $r->on_hand - (int) $r->reserved;

            return ['product' => ['id' => $r->public_id, 'sku' => $r->sku, 'slug' => $r->slug, 'status' => $r->status],
                'on_hand' => (int) $r->on_hand, 'reserved' => (int) $r->reserved, 'available' => $available,
                'level' => $available <= 0 ? 'out_of_stock' : ($available <= $threshold ? 'limited' : 'in_stock')];
        })->all(), 'totals' => []];
    }

    /**
     * Commission totals by status, per product or per marketer, per currency (D-151).
     *
     * @param  Filters  $f
     * @return Result
     */
    private function commissions(array $f): array
    {
        $by = in_array($f['group_by'] ?? 'status', ['product', 'marketer', 'status'], true) ? ($f['group_by'] ?? 'status') : 'status';
        $q = DB::table('commissions as c')->join('order_items as i', 'i.id', '=', 'c.order_item_id')->join('products as p', 'p.id', '=', 'i.product_id')
            ->join('reseller_profiles as rp', 'rp.id', '=', 'c.reseller_profile_id')->join('users as u', 'u.id', '=', 'rp.user_id')
            ->whereBetween('c.pending_at', [$f['from'], $f['to']])
            ->when(! empty($f['currency']), fn ($q) => $q->where('c.currency', $f['currency']))
            ->when(! empty($f['category_id']), fn ($q) => $q->where('p.category_id', $f['category_id']))
            ->when(! empty($f['reseller_id']), fn ($q) => $q->where('u.public_id', $f['reseller_id']));

        $keys = match ($by) {
            'product' => ['p.public_id', 'p.slug'],
            'marketer' => ['u.public_id', 'u.name'],
            default => [],
        };
        $rows = (clone $q)->groupBy(array_merge(['c.currency', 'c.status'], $keys))->orderBy('c.currency')->orderBy('c.status')
            ->get(array_merge([DB::raw('c.currency as currency'), DB::raw('c.status as status'), DB::raw('COUNT(*) as count'),
                DB::raw('SUM(c.gross_amount) as gross'), DB::raw('SUM(c.reversed_amount) as reversed'), DB::raw('SUM(c.net_amount) as net'), DB::raw('SUM(c.paid_amount) as paid')],
                $by === 'product' ? [DB::raw('p.public_id as key_id'), DB::raw('p.slug as key_name')] : ($by === 'marketer' ? [DB::raw('u.public_id as key_id'), DB::raw('u.name as key_name')] : [])));

        $totals = (clone $q)->whereNotIn('c.status', ['cancelled', 'reversed'])->groupBy('c.currency')->selectRaw('SUM(c.net_amount) as v, c.currency as k')->pluck('v', 'k')
            ->map(fn ($v) => self::money($v))->all();

        return ['rows' => $rows->map(fn (object $r): array => array_filter([
            'currency' => $r->currency, 'status' => $r->status,
            $by => $by === 'status' ? null : ['id' => $r->key_id, 'name' => $r->key_name],
            'count' => (int) $r->count, 'gross' => self::money($r->gross), 'reversed' => self::money($r->reversed),
            'net' => self::money($r->net), 'paid' => self::money($r->paid),
        ], fn ($v) => $v !== null))->all(), 'totals' => $totals];
    }

    /**
     * @param  Filters  $f
     * @return Result
     */
    private function payouts(array $f): array
    {
        $q = DB::table('payout_requests as r')->join('reseller_profiles as rp', 'rp.id', '=', 'r.reseller_profile_id')->join('users as u', 'u.id', '=', 'rp.user_id')
            ->whereBetween('r.created_at', [$f['from'], $f['to']])
            ->when(! empty($f['currency']), fn ($q) => $q->where('r.wallet_currency', $f['currency']))
            ->when(! empty($f['reseller_id']), fn ($q) => $q->where('u.public_id', $f['reseller_id']));
        $rows = (clone $q)->groupBy('r.wallet_currency', 'r.payout_currency', 'r.status')->orderBy('r.wallet_currency')->orderBy('r.status')
            ->get([DB::raw('r.wallet_currency as currency'), DB::raw('r.payout_currency as payout_currency'), DB::raw('r.status as status'), DB::raw('COUNT(*) as count'),
                DB::raw('SUM(r.gross_amount) as gross'), DB::raw('SUM(r.converted_amount) as converted'), DB::raw('SUM(r.conversion_fee) as conversion_fees'),
                DB::raw('SUM(r.payout_fee) as payout_fees'), DB::raw('SUM(r.net_amount) as net')]);
        $totals = (clone $q)->where('r.status', 'paid')->groupBy('r.wallet_currency')->selectRaw('SUM(r.gross_amount) as v, r.wallet_currency as k')->pluck('v', 'k')
            ->map(fn ($v) => self::money($v))->all();

        return ['rows' => $rows->map(fn (object $r): array => [
            'currency' => $r->currency, 'payout_currency' => $r->payout_currency, 'status' => $r->status, 'count' => (int) $r->count,
            'gross' => self::money($r->gross), 'converted' => self::money($r->converted), 'conversion_fees' => self::money($r->conversion_fees),
            'payout_fees' => self::money($r->payout_fees), 'net' => self::money($r->net),
        ])->all(), 'totals' => $totals];
    }

    /**
     * Revenue by currency: collected payments, refunds, commissions and payouts paid (D-151).
     *
     * @param  Filters  $f
     * @return Result
     */
    private function finance(array $f): array
    {
        $between = [$f['from'], $f['to']];
        $cur = $f['currency'] ?? null;
        $paid = DB::table('payments')->whereIn('status', ['paid', 'partially_refunded', 'refunded'])->whereBetween('paid_at', $between)
            ->when($cur, fn ($q) => $q->where('currency', $cur))->groupBy('currency')->selectRaw('SUM(amount) as v, currency as k')->pluck('v', 'k');
        $refunds = DB::table('refunds')->where('status', 'completed')->whereBetween('processed_at', $between)
            ->when($cur, fn ($q) => $q->where('currency', $cur))->groupBy('currency')->selectRaw('SUM(amount) as v, currency as k')->pluck('v', 'k');
        $commissions = DB::table('commissions')->whereNotIn('status', ['cancelled', 'reversed'])->whereBetween('pending_at', $between)
            ->when($cur, fn ($q) => $q->where('currency', $cur))->groupBy('currency')->selectRaw('SUM(net_amount) as v, currency as k')->pluck('v', 'k');
        $payouts = DB::table('payout_requests')->where('status', 'paid')->whereBetween('updated_at', $between)
            ->when($cur, fn ($q) => $q->where('wallet_currency', $cur))->groupBy('wallet_currency')->selectRaw('SUM(gross_amount) as v, wallet_currency as k')->pluck('v', 'k');

        $currencies = collect([$paid, $refunds, $commissions, $payouts])->flatMap(fn ($c) => $c->keys())->unique()->sort()->values();
        $out = [];
        $totals = [];
        foreach ($currencies as $c) {
            $net = bcsub(self::money($paid[$c] ?? 0), self::money($refunds[$c] ?? 0), 2);
            $out[] = [
                'currency' => $c, 'payments_received' => self::money($paid[$c] ?? 0), 'refunds' => self::money($refunds[$c] ?? 0),
                'net_received' => $net, 'commissions' => self::money($commissions[$c] ?? 0), 'payouts_paid' => self::money($payouts[$c] ?? 0),
                'net_after_commissions' => bcsub($net, self::money($commissions[$c] ?? 0), 2),
            ];
            $totals[$c] = $net;
        }

        return ['rows' => $out, 'totals' => $totals];
    }

    /**
     * @param  Filters  $f
     * @return Result
     */
    private function cancellations(array $f): array
    {
        $orders = $this->orderQuery($f)->whereIn('status', ['cancelled', 'delivery_refused'])->groupBy('currency', 'status')
            ->get(['currency', 'status', DB::raw('COUNT(*) as orders'), DB::raw('SUM(grand_total) as total')]);
        $returns = DB::table('returns as r')->join('orders as o', 'o.id', '=', 'r.order_id')->whereBetween('r.created_at', [$f['from'], $f['to']])
            ->when(! empty($f['currency']), fn ($q) => $q->where('o.currency', $f['currency']))
            ->groupBy('o.currency', 'r.status', 'r.reason_type')
            ->get([DB::raw('o.currency as currency'), DB::raw('r.status as status'), DB::raw('r.reason_type as reason'), DB::raw('COUNT(*) as count')]);
        $refunded = DB::table('refunds')->where('status', 'completed')->whereNotNull('return_id')->whereBetween('processed_at', [$f['from'], $f['to']])
            ->when(! empty($f['currency']), fn ($q) => $q->where('currency', $f['currency']))->groupBy('currency')->selectRaw('SUM(amount) as v, currency as k')->pluck('v', 'k');

        $out = [];
        foreach ($orders as $r) {
            $out[] = ['type' => 'order', 'currency' => $r->currency, 'status' => $r->status, 'count' => (int) $r->orders, 'total' => self::money($r->total)];
        }
        foreach ($returns as $r) {
            $out[] = ['type' => 'return', 'currency' => $r->currency, 'status' => $r->status, 'reason' => $r->reason, 'count' => (int) $r->count];
        }
        foreach ($refunded as $currency => $amount) {
            $out[] = ['type' => 'return_refunds', 'currency' => $currency, 'total' => self::money($amount)];
        }
        usort($out, fn (array $a, array $b): int => [$a['currency'], $a['type']] <=> [$b['currency'], $b['type']]);

        return ['rows' => $out, 'totals' => []];
    }

    public static function money(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }
}
