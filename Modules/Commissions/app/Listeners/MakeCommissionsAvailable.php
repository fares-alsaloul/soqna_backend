<?php

namespace Modules\Commissions\Listeners;

use Modules\Commissions\Services\CommissionStateMachine;
use Modules\Returns\Events\ReturnWindowClosed;

/** D-14, BR-073: Approved → Available once the return window closed with nothing open. */
class MakeCommissionsAvailable
{
    public function __construct(private readonly CommissionStateMachine $commissions) {}

    public function handle(ReturnWindowClosed $event): void
    {
        $this->commissions->makeAvailableForOrder($event->order);
    }
}
