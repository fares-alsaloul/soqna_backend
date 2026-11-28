<?php

namespace Modules\Payouts\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Payouts\Models\PayoutRequest;

/** The transfer was confirmed: the payout is paid and its commissions updated (D-15). P18 notifies. */
class PayoutPaid implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly PayoutRequest $payout) {}
}
