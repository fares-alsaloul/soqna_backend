<?php

namespace Modules\Orders\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Orders\Models\Order;

/** The order was cancelled; its stock is released. P16 cancels its commissions, P18 notifies. */
class OrderCancelled implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Order $order, public readonly ?string $reason) {}
}
