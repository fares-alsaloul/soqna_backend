<?php

namespace Modules\Payouts\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Payouts\Models\PayoutRequest;

/** Finance approved the payout; it awaits the external transfer (not paid yet). P18 notifies. */
class PayoutApproved implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly PayoutRequest $payout) {}
}
