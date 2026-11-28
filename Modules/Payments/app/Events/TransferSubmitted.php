<?php

namespace Modules\Payments\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Payments\Models\PaymentTransferAttempt;

/** A transfer proof awaits review (D-92). Finance is notified in-app (D-128). */
class TransferSubmitted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly PaymentTransferAttempt $attempt) {}
}
