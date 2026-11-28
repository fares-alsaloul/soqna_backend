<?php

namespace Modules\Commissions\Listeners;

use Modules\Commissions\Services\CommissionStateMachine;
use Modules\Orders\Models\Order;
use Modules\Payments\Events\RefundCompleted;

/**
 * D-117: refunds from returns are already reversed by OrderItemReturned, and refunds from cancellations by
 * OrderCancelled. A refund by decision (no return) holds the order's commissions for finance to decide.
 */
class HoldCommissionsOnRefund
{
    public function __construct(private readonly CommissionStateMachine $commissions) {}

    public function handle(RefundCompleted $event): void
    {
        $refund = $event->refund;
        if ($refund->return_id !== null || ! str_starts_with($refund->idempotency_key, 'manual:')) {
            return;
        }
        $order = Order::query()->whereKey($refund->payment()->value('order_id'))->first();
        if ($order !== null) {
            $this->commissions->holdForRefund($order, $refund->public_id);
        }
    }
}
