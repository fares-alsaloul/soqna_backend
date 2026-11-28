<?php

namespace Modules\Commissions\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Commissions\Models\Commission;

/** Every commission transition (from = null on creation). Notifications (P18) listen. Sent after commit. */
class CommissionStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Commission $commission, public readonly ?string $from, public readonly string $to) {}
}
