<?php

namespace Modules\Auth\Events;

use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A customer account was created. Carries the anonymous referral visitor token the app sent with the
 * registration, so the Referrals module can link earlier clicks to the account (P12). Sent after commit.
 */
class UserRegistered implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly User $user, public readonly ?string $visitorToken = null) {}
}
