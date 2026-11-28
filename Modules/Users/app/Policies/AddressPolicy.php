<?php

namespace Modules\Users\Policies;

use App\Models\User;
use Modules\Users\Models\Address;

/**
 * Ownership policy (threat T1, IDOR). Controllers also scope lookups to the owner, so another
 * user's address is reported as 404; this policy is the second line of defence.
 */
class AddressPolicy
{
    public function view(User $user, Address $address): bool
    {
        return $address->user_id === $user->id;
    }

    public function update(User $user, Address $address): bool
    {
        return $address->user_id === $user->id;
    }
}
