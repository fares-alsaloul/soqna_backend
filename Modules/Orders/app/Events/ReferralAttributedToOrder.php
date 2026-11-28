<?php

namespace Modules\Orders\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Orders\Models\Order;

/** An order line was attributed to a marketer, with its commission snapshot (D-22, D-61). Sent after commit. */
class ReferralAttributedToOrder implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Order $order, public readonly int $orderItemId) {}
}
