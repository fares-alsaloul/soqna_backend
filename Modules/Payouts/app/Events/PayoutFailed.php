<?php

namespace Modules\Payouts\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Payouts\Models\PayoutRequest;

/** The transfer failed; the held amount is available again (D-15). P18 notifies. */
class PayoutFailed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly PayoutRequest $payout) {}
}
