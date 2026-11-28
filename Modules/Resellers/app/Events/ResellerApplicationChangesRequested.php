<?php

namespace Modules\Resellers\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Resellers\Models\ResellerApplication;

/** Review decision on a marketer application (P11). Notifications listen in P18. Sent after commit. */
class ResellerApplicationChangesRequested implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly ResellerApplication $application) {}
}
