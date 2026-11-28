<?php

namespace Modules\Resellers\Services;

use App\Enums\UserStatus;
use App\Models\User;
use Modules\Auth\Services\PermissionService;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerProfile;

/**
 * The one answer to "is this user an approved marketer who is not suspended, right now?" (BR-185, BR-188).
 *
 * Used by the marketer routes (middleware "reseller.active") and by P12, P16 and P17.
 * Do not repeat this check anywhere else.
 */
class ResellerEligibility
{
    public function __construct(private readonly PermissionService $permissions) {}

    public function isActive(?User $user): bool
    {
        return $this->activeProfile($user) !== null;
    }

    /** The active profile, or null when the user is not an approved, active marketer. */
    public function activeProfile(?User $user): ?ResellerProfile
    {
        if ($user === null || $user->status !== UserStatus::Active || ! in_array('reseller', $this->permissions->rolesFor($user), true)) {
            return null;
        }

        return ResellerProfile::query()
            ->where('user_id', $user->id)
            ->where('status', ResellerProfileStatus::Active)
            ->first();
    }
}
