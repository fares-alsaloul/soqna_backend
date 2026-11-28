<?php

namespace Modules\Notifications\Listeners;

use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Modules\Commissions\Events\CommissionStatusChanged;
use Modules\Notifications\Services\Notifier;
use Modules\Orders\Events\CommissionAmountUnavailable;
use Modules\Payments\Events\OrderPaid;
use Modules\Payments\Events\TransferSubmitted;
use Modules\Payouts\Events\PayoutApproved;
use Modules\Payouts\Events\PayoutFailed;
use Modules\Payouts\Events\PayoutPaid;
use Modules\Payouts\Events\PayoutRejected;
use Modules\Payouts\Events\PayoutRequested;
use Modules\Payouts\Models\PayoutRequest;
use Modules\Payouts\Services\PayoutReviewService;
use Modules\Resellers\Events\ResellerApplicationApproved;
use Modules\Resellers\Events\ResellerApplicationChangesRequested;
use Modules\Resellers\Events\ResellerApplicationRejected;
use Modules\Resellers\Events\ResellerApplicationSubmitted;

/**
 * What marketers and staff are told (P18).
 *
 * Marketers: the application decision; "an order through your link" after the money is confirmed, with the product
 * and quantity only, never an amount or anything about the customer (D-35, D-50, D-113); commission availability
 * as a push, other commission steps in-app only (D-131); and each payout step.
 * Staff (in-app only, by permission, D-128): new application, transfer proof to review, new payout request,
 * commission without an exchange rate (BR-027).
 */
class MarketerAndStaffNotifications
{
    public function __construct(private readonly Notifier $notifier) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(ResellerApplicationApproved::class, [self::class, 'applicationApproved']);
        $events->listen(ResellerApplicationRejected::class, [self::class, 'applicationRejected']);
        $events->listen(ResellerApplicationChangesRequested::class, [self::class, 'applicationChanges']);
        $events->listen(OrderPaid::class, [self::class, 'attributedOrder']);
        $events->listen(CommissionStatusChanged::class, [self::class, 'commission']);
        $events->listen(PayoutApproved::class, [self::class, 'payoutApproved']);
        $events->listen(PayoutRejected::class, [self::class, 'payoutRejected']);
        $events->listen(PayoutPaid::class, [self::class, 'payoutPaid']);
        $events->listen(PayoutFailed::class, [self::class, 'payoutFailed']);

        $events->listen(ResellerApplicationSubmitted::class, [self::class, 'staffApplication']);
        $events->listen(TransferSubmitted::class, [self::class, 'staffTransfer']);
        $events->listen(PayoutRequested::class, [self::class, 'staffPayout']);
        $events->listen(CommissionAmountUnavailable::class, [self::class, 'staffMissingRate']);
    }

    public function applicationApproved(ResellerApplicationApproved $e): void
    {
        $this->notifier->notify($e->application->user_id, 'reseller_approved', [], ['screen' => 'marketer_home'], "application:{$e->application->id}:approved");
    }

    public function applicationRejected(ResellerApplicationRejected $e): void
    {
        $a = $e->application;
        $this->notifier->notify($a->user_id, 'reseller_rejected', ['reason' => (string) $a->review_note], ['screen' => 'application'], "application:{$a->id}:rejected");
    }

    public function applicationChanges(ResellerApplicationChangesRequested $e): void
    {
        $a = $e->application;
        $this->notifier->notify($a->user_id, 'reseller_changes_requested', ['reason' => (string) $a->review_note], ['screen' => 'application'],
            "application:{$a->id}:changes:".((string) $a->updated_at));
    }

    /** D-50: after the money is confirmed; product and quantity only. Self purchases never count (D-13). */
    public function attributedOrder(OrderPaid $e): void
    {
        $lines = DB::table('order_items as i')
            ->join('referral_attributions as a', 'a.id', '=', 'i.referral_attribution_id')
            ->join('referral_links as l', 'l.id', '=', 'a.referral_link_id')
            ->join('reseller_profiles as p', 'p.id', '=', 'l.reseller_profile_id')
            ->where('i.order_id', $e->order->id)->where('p.user_id', '!=', $e->order->user_id)
            ->get(['i.id', 'i.product_name', 'i.quantity', 'p.user_id']);

        foreach ($lines as $line) {
            $this->notifier->notify((int) $line->user_id, 'attributed_order', ['product' => (string) $line->product_name, 'quantity' => (int) $line->quantity],
                ['screen' => 'attributed_orders'], "attributed:{$line->id}");
        }
    }

    /** D-131: available is a push; approved, cancelled and reversed are in-app only; creation and paid say nothing. */
    public function commission(CommissionStatusChanged $e): void
    {
        if (! in_array($e->to, ['approved', 'available', 'cancelled', 'reversed'], true)) {
            return;
        }
        $c = $e->commission;
        $userId = (int) DB::table('reseller_profiles')->where('id', $c->reseller_profile_id)->value('user_id');
        $product = (string) DB::table('order_items')->where('id', $c->order_item_id)->value('product_name');
        $this->notifier->notify($userId, "commission_{$e->to}", ['product' => $product, 'amount' => $c->net_amount.' '.$c->currency],
            ['screen' => 'commission', 'id' => $c->public_id], "commission:{$c->id}:{$e->to}", push: $e->to === 'available');
    }

    public function payoutApproved(PayoutApproved $e): void
    {
        $this->payout($e->payout, 'payout_approved', []);
    }

    public function payoutRejected(PayoutRejected $e): void
    {
        if ($e->payout->rejection_reason === PayoutReviewService::CANCELLED_BY_RESELLER) {
            return; // the marketer cancelled it themself
        }
        $this->payout($e->payout, 'payout_rejected', ['reason' => (string) $e->payout->rejection_reason]);
    }

    public function payoutPaid(PayoutPaid $e): void
    {
        $this->payout($e->payout, 'payout_paid', []);
    }

    public function payoutFailed(PayoutFailed $e): void
    {
        $this->payout($e->payout, 'payout_failed', ['reason' => (string) $e->payout->failure_reason]);
    }

    public function staffApplication(ResellerApplicationSubmitted $e): void
    {
        $this->notifier->notifyPermission('reseller_applications.review', 'staff_application_submitted', [],
            ['screen' => 'admin_application', 'id' => $e->application->public_id], "application:{$e->application->id}:submitted:".((string) $e->application->updated_at));
    }

    public function staffTransfer(TransferSubmitted $e): void
    {
        $a = $e->attempt;
        $this->notifier->notifyPermission('payment_transfers.verify', 'staff_transfer_submitted', ['amount' => $a->expected_amount.' '.$a->currency],
            ['screen' => 'admin_transfer', 'id' => $a->public_id], "transfer:{$a->id}:submitted");
    }

    public function staffPayout(PayoutRequested $e): void
    {
        $p = $e->payout;
        $this->notifier->notifyPermission('payouts.approve', 'staff_payout_requested', ['amount' => $p->gross_amount.' '.$p->wallet_currency],
            ['screen' => 'admin_payout', 'id' => $p->public_id], "payout:{$p->id}:requested");
    }

    /** BR-027: an attributed line kept its attribution but no commission amount (no exchange rate in force). */
    public function staffMissingRate(CommissionAmountUnavailable $e): void
    {
        $this->notifier->notifyPermission('exchange_rates.manage', 'staff_commission_rate_missing', ['currency' => $e->order->currency],
            ['screen' => 'admin_exchange_rates'], "order:{$e->order->id}:rate-missing:{$e->productId}");
    }

    /** @param  array<string, scalar|null>  $params */
    private function payout(PayoutRequest $payout, string $type, array $params): void
    {
        $userId = (int) DB::table('reseller_profiles')->where('id', $payout->reseller_profile_id)->value('user_id');
        $this->notifier->notify($userId, $type, array_merge(['amount' => $payout->net_amount.' '.$payout->payout_currency], $params),
            ['screen' => 'payout', 'id' => $payout->public_id], "payout:{$payout->id}:{$type}");
    }
}
