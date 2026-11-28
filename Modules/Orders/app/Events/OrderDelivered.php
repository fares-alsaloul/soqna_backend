<?php

namespace Modules\Orders\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Orders\Models\Order;

/** The order was delivered; its return window is fixed on it (D-108). P16 approves commissions, P18 notifies. */
class OrderDelivered implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Order $order) {}
}
