<?php

namespace Modules\Payments\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Payments\Models\Refund;

/** Money was given back. P16 reverses commissions per D-56 (late refunds), P18 notifies. */
class RefundCompleted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly Refund $refund) {}
}
