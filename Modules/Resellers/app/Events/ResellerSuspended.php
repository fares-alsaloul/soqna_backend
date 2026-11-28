<?php

namespace Modules\Resellers\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Resellers\Models\ResellerProfile;

/**
 * A marketer was suspended (P11). Sent after commit.
 * The owning phases apply the effects (links P12, commissions P16, payouts P17, D-23, D-55); nothing is deleted here.
 */
class ResellerSuspended implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly ResellerProfile $profile) {}
}
