<?php

namespace Modules\Resellers\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Resellers\Models\ResellerProfile;

/**
 * A suspended marketer was reactivated (P11). Sent after commit.
 * The owning phases apply the effects (links P12, commissions P16, payouts P17, D-23, D-55); nothing is deleted here.
 */
class ResellerReactivated implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly ResellerProfile $profile) {}
}
