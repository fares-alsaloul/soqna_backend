<?php

namespace Modules\Commissions\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Commissions\Enums\CommissionStatus as S;
use Modules\Commissions\Events\CommissionStatusChanged;
use Modules\Commissions\Models\Commission;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Returns\Enums\DisputeStatus;
use Modules\Wallet\Enums\ResellerWalletTransactionEntryType as Entry;
use Modules\Wallet\Services\LedgerService;

/**
 * The only way a commission changes (state machine §9, D-08, D-14, D-95, D-113 to D-118).
 *
 * - Created Pending when the order is paid (OrderPaid), from each attributed line's frozen snapshot (D-22):
 *   unit amount × quantity (D-03). One per line (unique order_item_id, BR-081); a repeated event creates nothing.
 * - Approved at delivery; for COD, payment and delivery are the same moment, so it is approved right away.
 * - Available after the return window (batch 3). Paid comes from payouts (P17).
 * - Automatic only (D-08): a review hold or an open dispute on the line or the order stops the automatic steps.
 * - Every transition is recorded in commission_status_history and moves the ledger in the same transaction
 *   (D-114: pending → approved → available).
 */
class CommissionStateMachine
{
    /** @var array<string, list<string>> */
    public const TRANSITIONS = [
        'pending' => ['approved', 'cancelled', 'reversed'],
        'approved' => ['available', 'cancelled', 'reversed'],
        'available' => ['paid', 'reversed'],
        'paid' => ['reversed'],
        'cancelled' => [],
        'reversed' => [],
    ];

    /** Bucket holding a commission's net amount in each status. */
    public const BUCKET = ['pending' => 'pending', 'approved' => 'approved', 'available' => 'available'];

    public function __construct(private readonly LedgerService $ledger, private readonly AuditLogger $audit) {}

    public function canTransition(Commission $commission, S $to): bool
    {
        return in_array($to->value, self::TRANSITIONS[$commission->status->value], true);
    }

    /**
     * OrderPaid: one Pending commission per attributed line that has a commission amount. Lines bought by the
     * marketer themself get none (D-13, D-115), even if an attribution was injected.
     *
     * @return list<Commission>
     */
    public function createForOrder(Order $order): array
    {
        $created = [];
        $lines = DB::table('order_items as i')
            ->join('referral_attributions as a', 'a.id', '=', 'i.referral_attribution_id')
            ->join('referral_links as l', 'l.id', '=', 'a.referral_link_id')
            ->join('reseller_profiles as p', 'p.id', '=', 'l.reseller_profile_id')
            ->where('i.order_id', $order->id)->whereNotNull('i.commission_unit_amount')
            ->orderBy('i.id')
            ->get(['i.id as item_id', 'i.quantity', 'i.commission_unit_amount', 'a.id as attribution_id', 'l.id as link_id', 'p.id as profile_id', 'p.user_id as marketer_user_id']);

        foreach ($lines as $line) {
            if ((int) $line->marketer_user_id === $order->user_id) {
                $this->audit->record('commissions.self_purchase_skipped', $order, meta: ['order_item_id' => $line->item_id]);

                continue;
            }

            $commission = DB::transaction(function () use ($order, $line): ?Commission {
                if (Commission::query()->where('order_item_id', $line->item_id)->lockForUpdate()->exists()) {
                    return null; // already created (BR-081): a repeated OrderPaid does nothing
                }
                $gross = bcmul((string) $line->commission_unit_amount, (string) $line->quantity, 2);
                $commission = new Commission;
                $commission->forceFill([
                    'order_item_id' => $line->item_id,
                    'reseller_profile_id' => $line->profile_id,
                    'referral_link_id' => $line->link_id,
                    'referral_attribution_id' => $line->attribution_id,
                    'currency' => $order->currency,
                    'quantity' => $line->quantity,
                    'unit_amount' => $line->commission_unit_amount,
                    'gross_amount' => $gross,
                    'net_amount' => $gross,
                    'status' => S::Pending,
                    'pending_at' => now(),
                ])->save();
                $this->history($commission, null, S::Pending, null, 'order_paid', 'order', $order->id);
                if (bccomp($gross, '0', 2) > 0) {
                    $this->ledger->post($commission->reseller_profile_id, $commission->currency, Entry::CommissionCreated, null, 'pending', $gross,
                        "commission:{$commission->id}:created", ['commission_id' => $commission->id]);
                }

                return $commission;
            });

            if ($commission !== null) {
                $created[] = $commission;
                CommissionStatusChanged::dispatch($commission, null, S::Pending->value);
            }
        }

        // COD: collection and delivery are one moment (D-107), so OrderDelivered came first; approve now (BR-072).
        if ($order->refresh()->status === OrderStatus::Delivered) {
            $this->approveForOrder($order);
        }

        return $created;
    }

    /**
     * P26 / F-01: attributed lines of paid orders that never got their commission, because creating it failed
     * after the payment committed (OrderPaid runs after the payment transaction). Lines bought by the marketer
     * themself are not missing (D-13). Lines with a returned quantity are left to finance: creating them now would
     * pay for units already returned.
     *
     * @return array{repair: Collection<int, int>, review: Collection<int, int>} order ids
     */
    public function ordersMissingCommissions(?int $orderId = null, int $limit = 1000): array
    {
        $lines = DB::table('order_items as i')
            ->join('orders as o', 'o.id', '=', 'i.order_id')
            ->join('payments as p', 'p.order_id', '=', 'o.id')
            ->join('referral_attributions as a', 'a.id', '=', 'i.referral_attribution_id')
            ->join('referral_links as l', 'l.id', '=', 'a.referral_link_id')
            ->join('reseller_profiles as rp', 'rp.id', '=', 'l.reseller_profile_id')
            ->whereNotNull('i.commission_unit_amount')
            ->where('p.status', 'paid')
            ->whereNotIn('o.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryRefused->value])
            ->whereColumn('rp.user_id', '!=', 'o.user_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('commissions as c')->whereColumn('c.order_item_id', 'i.id'))
            ->when($orderId !== null, fn ($q) => $q->where('o.id', $orderId));

        return [
            'repair' => (clone $lines)->where('i.returned_quantity', 0)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('order_items as r')->whereColumn('r.order_id', 'o.id')->where('r.returned_quantity', '>', 0))
                ->distinct()->orderBy('o.id')->limit($limit)->pluck('o.id'),
            'review' => (clone $lines)->where('i.returned_quantity', '>', 0)->distinct()->orderBy('o.id')->limit($limit)->pluck('o.id'),
        ];
    }

    /**
     * Creates the missing commissions of one paid order (F-01) through the normal path, so the snapshot, the
     * ledger, the history, the self-purchase rule and approval at delivery all apply. Safe to repeat: createForOrder
     * locks each line and skips lines that already have a commission.
     *
     * @return list<Commission>
     */
    public function repairOrder(Order $order): array
    {
        if ($this->ordersMissingCommissions($order->id)['repair']->isEmpty()) {
            return [];
        }
        $created = $this->createForOrder($order);
        if ($created !== []) {
            $this->audit->record('commissions.repaired', $order, after: [
                'commissions' => array_map(fn (Commission $c) => $c->id, $created),
            ], meta: ['reason' => 'missing after payment (F-01)']);
        }

        return $created;
    }

    /** OrderDelivered: Pending → Approved, unless held or disputed. */
    public function approveForOrder(Order $order): void
    {
        foreach ($this->ofOrder($order, [S::Pending]) as $commission) {
            if ($this->blocked($commission)) {
                continue;
            }
            $this->transition($commission, S::Approved, null, 'order_delivered', 'order', $order->id);
        }
    }

    /**
     * OrderCancelled: the order earns nothing. Pending and Approved are cancelled; Available and Paid are held for
     * finance to decide (D-118), never reversed automatically.
     */
    public function cancelForOrder(Order $order, ?string $reason): void
    {
        foreach ($this->ofOrder($order, [S::Pending, S::Approved, S::Available, S::Paid]) as $commission) {
            if (in_array($commission->status, [S::Pending, S::Approved], true)) {
                $this->transition($commission, S::Cancelled, null, 'order_cancelled'.($reason === null ? '' : ": {$reason}"), 'order', $order->id);
            } else {
                $this->hold($commission, 'order_cancelled after '.$commission->status->value, null);
            }
        }
    }

    /**
     * One transition, with its ledger movement and history, under a row lock. Moving the net amount:
     * pending→approved and approved→available move it between buckets; cancelled and reversed take it out.
     */
    public function transition(Commission $commission, S $to, ?User $actor, ?string $reason, ?string $refType = null, ?int $refId = null): Commission
    {
        $from = null;
        $commission = DB::transaction(function () use ($commission, $to, $actor, $reason, $refType, $refId, &$from): Commission {
            $commission = Commission::query()->whereKey($commission->id)->lockForUpdate()->firstOrFail();
            $from = $commission->status;
            if (! $this->canTransition($commission, $to)) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'commissions.transition_not_allowed', ['from' => $from->value, 'to' => $to->value]);
            }

            $amount = (string) $commission->net_amount;
            // A paid commission reversed after review is taken back from the available balance (D-56, BR-084).
            $fromBucket = $from === S::Paid && $to === S::Reversed ? 'available' : (self::BUCKET[$from->value] ?? null);
            $entry = match ($to) {
                S::Approved => Entry::CommissionApproved,
                S::Available => Entry::CommissionMadeAvailable,
                S::Cancelled => Entry::CommissionCancelled,
                S::Reversed => Entry::CommissionReversed,
                default => null, // paid: moved by the payout entries (P17)
            };
            if ($entry !== null && $fromBucket !== null && bccomp($amount, '0', 2) > 0) {
                $this->ledger->post($commission->reseller_profile_id, $commission->currency, $entry, $fromBucket, self::BUCKET[$to->value] ?? null,
                    $amount, "commission:{$commission->id}:{$to->value}", ['commission_id' => $commission->id, 'actor' => $actor, 'note' => $reason]);
            }

            $commission->forceFill(array_merge(
                ['status' => $to, $to->value.'_at' => now()],
                // Fully reversed: nothing is left to earn (net = gross − reversed, CHECK in the schema).
                $to === S::Reversed ? ['reversed_amount' => $commission->gross_amount, 'net_amount' => '0'] : [],
            ))->save();
            $this->history($commission, $from, $to, $actor, $reason, $refType, $refId);

            return $commission;
        });

        if ($actor !== null) {
            $this->audit->record('commissions.status_changed', $commission, before: ['status' => $from?->value], after: ['status' => $to->value], actor: $actor, meta: ['reason' => $reason]);
        }
        CommissionStatusChanged::dispatch($commission, $from?->value, $to->value);

        return $commission;
    }

    /** Review hold (BR-076): not a status; it stops the automatic steps until finance decides. */
    public function hold(Commission $commission, string $reason, ?User $actor): Commission
    {
        $commission->forceFill(['review_hold' => true, 'review_hold_reason' => mb_substr($reason, 0, 500)])->save();
        $this->audit->record('commissions.review_hold', $commission, after: ['reason' => $reason], actor: $actor);

        return $commission;
    }

    /**
     * OrderItemReturned (BR-080, D-117): only the returned quantity's commission is reversed, unit × quantity.
     * Pending, approved and available are reversed automatically (available may go negative); a paid commission is
     * held for finance. Returning everything makes it Reversed. Once per return and line.
     */
    public function reverseForReturn(OrderItem $item, int $quantity, int $returnId): void
    {
        $commission = Commission::query()->where('order_item_id', $item->id)->first();
        if ($commission === null || in_array($commission->status, [S::Cancelled, S::Reversed], true)) {
            return;
        }
        if ($commission->status === S::Paid) {
            $this->hold($commission, "returned x{$quantity} after payout (return {$returnId})", null);

            return;
        }

        $changed = DB::transaction(function () use ($commission, $quantity, $returnId): ?Commission {
            $commission = Commission::query()->whereKey($commission->id)->lockForUpdate()->firstOrFail();
            $done = DB::table('commission_status_history')->where('commission_id', $commission->id)
                ->where('reference_type', 'return')->where('reference_id', $returnId)->exists();
            $left = $commission->quantity - $commission->returned_quantity;
            if ($done || $left <= 0 || ! in_array($commission->status, [S::Pending, S::Approved, S::Available], true)) {
                return null;
            }

            $returned = min($quantity, $left);
            $amount = bcmul((string) $commission->unit_amount, (string) $returned, 2);
            if (bccomp($amount, (string) $commission->net_amount, 2) > 0) {
                $amount = (string) $commission->net_amount;
            }
            $bucket = self::BUCKET[$commission->status->value];
            if (bccomp($amount, '0', 2) > 0) {
                $this->ledger->post($commission->reseller_profile_id, $commission->currency, Entry::CommissionReversed, $bucket, null, $amount,
                    "commission:{$commission->id}:return:{$returnId}", ['commission_id' => $commission->id, 'note' => "return {$returnId}"]);
            }

            $from = $commission->status;
            $full = $commission->returned_quantity + $returned >= $commission->quantity;
            $commission->forceFill(array_merge([
                'returned_quantity' => $commission->returned_quantity + $returned,
                'reversed_amount' => bcadd((string) $commission->reversed_amount, $amount, 2),
                'net_amount' => bcsub((string) $commission->net_amount, $amount, 2),
            ], $full ? ['status' => S::Reversed, 'reversed_at' => now()] : []))->save();
            // A partial return keeps the status; the history row records the reversed part.
            $this->history($commission, $from, $full ? S::Reversed : $from, null, "returned x{$returned}: -{$amount}", 'return', $returnId);

            return $commission;
        });

        if ($changed !== null && $changed->status === S::Reversed) {
            CommissionStatusChanged::dispatch($changed, $commission->status->value, S::Reversed->value);
        }
    }

    /**
     * ReturnWindowClosed and the hourly sweep: Approved → Available once the stored window ended (D-14, D-108),
     * with no open dispute or return and no review hold (BR-073). Idempotent.
     */
    public function makeAvailableForOrder(Order $order): void
    {
        $order->refresh();
        if ($order->return_window_closed_at === null) {
            return;
        }
        foreach ($this->ofOrder($order, [S::Approved]) as $commission) {
            if (! $this->blocked($commission) && bccomp((string) $commission->net_amount, '0', 2) > 0) {
                $this->transition($commission, S::Available, null, 'return_window_closed', 'order', $order->id);
            }
        }
    }

    /**
     * Finance decides on a held commission (commissions.review, D-115 to D-118): continue lifts the hold and lets
     * the automatic steps run again; reject cancels it (pending, approved) or reverses it (available, paid).
     */
    public function decideHold(Commission $commission, bool $continue, string $reason, User $staff): Commission
    {
        $commission = Commission::query()->findOrFail($commission->id);
        if (! $commission->review_hold) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'commissions.not_held');
        }

        $commission->forceFill(['review_hold' => false, 'review_hold_reason' => null])->save();
        $this->audit->record($continue ? 'commissions.hold_released' : 'commissions.hold_rejected', $commission, actor: $staff, meta: ['reason' => $reason]);

        if (! $continue) {
            return match ($commission->status) {
                S::Pending, S::Approved => $this->transition($commission, S::Cancelled, $staff, "review rejected: {$reason}"),
                S::Available, S::Paid => $this->transition($commission, S::Reversed, $staff, "review rejected: {$reason}"),
                default => $commission,
            };
        }

        /** @var Order $order */
        $order = Order::query()->findOrFail(OrderItem::query()->whereKey($commission->order_item_id)->value('order_id'));
        if ($commission->status === S::Pending && $order->status === OrderStatus::Delivered) {
            $this->approveForOrder($order);
        }
        $this->makeAvailableForOrder($order);

        return $commission->refresh();
    }

    /** RefundCompleted without a return (D-117): a refund by decision holds the order's commissions for review. */
    public function holdForRefund(Order $order, string $refundId): void
    {
        foreach ($this->ofOrder($order, [S::Pending, S::Approved, S::Available, S::Paid]) as $commission) {
            $this->hold($commission, "refund {$refundId} by decision", null);
        }
    }

    /** D-116: a review hold, or an open dispute on the line or on the whole order. */
    public function blocked(Commission $commission): bool
    {
        if ($commission->review_hold) {
            return true;
        }
        $orderId = OrderItem::query()->whereKey($commission->order_item_id)->value('order_id');

        return DB::table('disputes')->where('order_id', $orderId)->where('status', DisputeStatus::Open->value)
            ->where(fn ($q) => $q->whereNull('order_item_id')->orWhere('order_item_id', $commission->order_item_id))
            ->exists();
    }

    /**
     * @param  list<S>  $statuses
     * @return Collection<int, Commission>
     */
    public function ofOrder(Order $order, array $statuses): Collection
    {
        return Commission::query()
            ->whereIn('order_item_id', OrderItem::query()->where('order_id', $order->id)->pluck('id'))
            ->whereIn('status', array_map(fn (S $s) => $s->value, $statuses))
            ->orderBy('id')->get();
    }

    private function history(Commission $commission, ?S $from, S $to, ?User $actor, ?string $reason, ?string $refType, ?int $refId): void
    {
        DB::table('commission_status_history')->insert([
            'commission_id' => $commission->id, 'from_status' => $from?->value, 'to_status' => $to->value,
            'actor_id' => $actor?->id, 'reason' => $reason === null ? null : mb_substr($reason, 0, 500),
            'reference_type' => $refType, 'reference_id' => $refId, 'created_at' => now(),
        ]);
    }
}
