<?php

namespace Modules\Commissions\Listeners;

use Modules\Commissions\Services\CommissionStateMachine;
use Modules\Orders\Events\OrderCancelled;

/** A cancelled order earns nothing; Available or Paid commissions are held for review (D-118). */
class CancelCommissionsOnCancellation
{
    public function __construct(private readonly CommissionStateMachine $commissions) {}

    public function handle(OrderCancelled $event): void
    {
        $this->commissions->cancelForOrder($event->order, $event->reason);
    }
}
