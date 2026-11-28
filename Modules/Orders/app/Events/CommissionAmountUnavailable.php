<?php

namespace Modules\Orders\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Orders\Models\Order;

/**
 * An attributed line got no commission amount (no rule in force, or no exchange rate for a fixed commission).
 * The order goes ahead without a commission and the administration is alerted (BR-027, D-60). Sent after commit.
 */
class CommissionAmountUnavailable implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Order $order, public readonly int $productId) {}
}
