<?php

namespace Modules\Commissions\Http\Resources;

use Illuminate\Support\Facades\DB;
use Modules\Commissions\Models\Commission;

/**
 * A commission for the marketer (no customer data, D-35, BR-175) or for staff (with marketer and order).
 * Amounts stay in the commission's own currency (D-16); nothing sums currencies.
 */
class CommissionPresenter
{
    /** @return array<string, mixed> */
    public static function present(Commission $commission, bool $forStaff = false, bool $withHistory = false): array
    {
        $money = fn (mixed $a) => ['amount' => (string) $a, 'currency' => $commission->currency];
        $line = DB::table('order_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')
            ->where('i.id', $commission->order_item_id)->first(['o.public_id as order_id', 'i.product_name', 'i.sku', 'o.status as order_status']);

        $data = [
            'id' => $commission->public_id,
            // The marketer gets a short reference to tell lines apart, never the order itself.
            'order_reference' => $line === null ? null : substr((string) $line->order_id, -8),
            'product_name' => $line?->product_name,
            'quantity' => $commission->quantity,
            'returned_quantity' => $commission->returned_quantity,
            'unit_amount' => $money($commission->unit_amount),
            'gross_amount' => $money($commission->gross_amount),
            'reversed_amount' => $money($commission->reversed_amount),
            'net_amount' => $money($commission->net_amount),
            'paid_amount' => $money($commission->paid_amount),
            'status' => $commission->status->value,
            'under_review' => $commission->review_hold,
            'pending_at' => $commission->pending_at->toIso8601String(),
            'approved_at' => $commission->approved_at?->toIso8601String(),
            'available_at' => $commission->available_at?->toIso8601String(),
            'cancelled_at' => $commission->cancelled_at?->toIso8601String(),
            'reversed_at' => $commission->reversed_at?->toIso8601String(),
        ];

        if ($forStaff) {
            $marketer = DB::table('reseller_profiles as p')->join('users as u', 'u.id', '=', 'p.user_id')
                ->where('p.id', $commission->reseller_profile_id)->first(['u.public_id', 'u.name']);
            $data['order_id'] = $line?->order_id;
            $data['order_status'] = $line?->order_status;
            $data['sku'] = $line?->sku;
            $data['reseller'] = $marketer === null ? null : ['id' => $marketer->public_id, 'name' => $marketer->name];
            $data['link_code'] = DB::table('referral_links')->where('id', $commission->referral_link_id)->value('short_code');
            $data['review_hold_reason'] = $commission->review_hold_reason;
        }

        if ($withHistory) {
            $data['history'] = DB::table('commission_status_history')->where('commission_id', $commission->id)->orderBy('id')
                ->get(['from_status', 'to_status', 'reason', 'actor_id', 'created_at'])
                ->map(fn ($h) => array_filter([
                    'from' => $h->from_status, 'to' => $h->to_status, 'reason' => $h->reason,
                    'actor_id' => $forStaff ? $h->actor_id : null, // staff identities are not shown to marketers
                    'at' => $h->created_at,
                ], fn ($v, $k) => $forStaff || $k !== 'actor_id', ARRAY_FILTER_USE_BOTH))->all();
        }

        return $data;
    }
}
