<?php

namespace Modules\Payments\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Payments\Models\PaymentTransferAttempt;

/** A transfer proof was rejected with a reason (BR-215): the customer is told why and may submit again (D-101). */
class TransferRejected implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly PaymentTransferAttempt $attempt) {}
}
