<?php

namespace Modules\Payments\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Orders\Models\Order;
use Modules\Payments\Models\Payment;

/** The store confirmed the money (COD collection, or a verified transfer). P16 creates the Pending commission (D-95). */
class OrderPaid implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Order $order, public readonly Payment $payment) {}
}
