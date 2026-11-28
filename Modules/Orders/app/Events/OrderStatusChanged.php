<?php

namespace Modules\Orders\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Orders\Models\Order;

/** Every order transition (03-events.md). Notifications (P18) and commissions (P16) listen. Sent after commit. */
class OrderStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Order $order, public readonly string $from, public readonly string $to) {}
}
