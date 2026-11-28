<?php

namespace Modules\Commissions\Listeners;

use Modules\Commissions\Services\CommissionStateMachine;
use Modules\Orders\Events\OrderDelivered;

/** D-14: Pending → Approved at delivery (automatic, D-08). */
class ApproveCommissionsOnDelivery
{
    public function __construct(private readonly CommissionStateMachine $commissions) {}

    public function handle(OrderDelivered $event): void
    {
        $this->commissions->approveForOrder($event->order);
    }
}
