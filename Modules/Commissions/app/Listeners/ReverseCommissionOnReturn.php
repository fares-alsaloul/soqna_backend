<?php

namespace Modules\Commissions\Listeners;

use Modules\Commissions\Services\CommissionStateMachine;
use Modules\Returns\Events\OrderItemReturned;

/** BR-080, D-117: only the returned quantity's commission is reversed. */
class ReverseCommissionOnReturn
{
    public function __construct(private readonly CommissionStateMachine $commissions) {}

    public function handle(OrderItemReturned $event): void
    {
        $this->commissions->reverseForReturn($event->item, $event->quantity, $event->return->id);
    }
}
