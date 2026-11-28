<?php

namespace Modules\Payouts\Http\Resources;

use Illuminate\Support\Facades\DB;
use Modules\Payouts\Models\PayoutRequest;

/** A payout request with its own financial record (D-15): amounts, rate, fees and, on request, its allocations. */
class PayoutPresenter
{
    /** @return array<string, mixed> */
    public static function present(PayoutRequest $payout, bool $withItems = false, bool $forStaff = false): array
    {
        $w = fn (mixed $a) => ['amount' => (string) $a, 'currency' => $payout->wallet_currency];
        $p = fn (mixed $a) => ['amount' => (string) $a, 'currency' => $payout->payout_currency];

        $data = [
            'id' => $payout->public_id,
            'request_type' => $payout->request_type->value,
            'status' => $payout->status->value,
            'gross_amount' => $w($payout->gross_amount),
            'payout_currency' => $payout->payout_currency,
            'exchange_rate' => $payout->exchange_rate === null ? null : (string) $payout->exchange_rate,
            'converted_amount' => $p($payout->converted_amount),
            'conversion_fee' => $p($payout->conversion_fee),
            'payout_fee' => $p($payout->payout_fee),
            'net_amount' => $p($payout->net_amount),
            'payout_account_id' => $payout->payout_account_id,
            'rejection_reason' => $payout->rejection_reason,
            'failure_reason' => $payout->failure_reason,
            'reviewed_at' => $payout->reviewed_at?->toIso8601String(),
            'paid_at' => $payout->paid_at?->toIso8601String(),
            'failed_at' => $payout->failed_at?->toIso8601String(),
            'created_at' => $payout->created_at->toIso8601String(),
        ];

        if ($withItems) {
            $data['items'] = DB::table('payout_request_items as i')->join('commissions as c', 'c.id', '=', 'i.commission_id')
                ->where('i.payout_request_id', $payout->id)->orderBy('i.id')
                ->get(['c.public_id', 'i.amount', 'i.status'])
                ->map(fn ($r) => ['commission_id' => $r->public_id, 'amount' => $w($r->amount), 'status' => $r->status])->all();
        }
        if ($forStaff) {
            $data['reseller_profile_id'] = $payout->reseller_profile_id;
            $data['reviewed_by'] = $payout->reviewed_by;
        }

        return $data;
    }
}
