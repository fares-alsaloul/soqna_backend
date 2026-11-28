<?php

namespace Modules\Payouts\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Payouts\Models\PayoutRequest;

/** A payout was rejected or cancelled; the held amount is available again. P18 notifies. */
class PayoutRejected implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly PayoutRequest $payout) {}
}
