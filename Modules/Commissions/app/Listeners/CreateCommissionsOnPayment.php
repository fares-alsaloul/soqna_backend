<?php

namespace Modules\Commissions\Listeners;

use Modules\Commissions\Services\CommissionStateMachine;
use Modules\Payments\Events\OrderPaid;

/** D-95, D-113: commissions are created Pending when the store confirms the money. */
class CreateCommissionsOnPayment
{
    public function __construct(private readonly CommissionStateMachine $commissions) {}

    public function handle(OrderPaid $event): void
    {
        $this->commissions->createForOrder($event->order);
    }
}
