<?php

namespace Modules\Payouts\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Payouts\Models\PayoutRequest;

/** A payout was requested and its amount held (Processing, D-15). P18 notifies finance. */
class PayoutRequested implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly PayoutRequest $payout) {}
}
