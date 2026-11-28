<?php

namespace Modules\Resellers\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Resellers\Enums\ResellerProfileStatus as Status;
use Modules\Resellers\Events\ResellerReactivated;
use Modules\Resellers\Events\ResellerSuspended;
use Modules\Resellers\Models\ResellerProfile;

/**
 * Suspension and reactivation of a marketer profile (state machine §1.1, D-23, D-55, BR-063, BR-065).
 *
 * Suspension only blocks the marketer area (ResellerEligibility) and signals the change; it deletes nothing
 * and keeps the reseller role, so reactivation restores access. Effects on links, attributions, commissions and
 * payouts belong to P12, P16 and P17, which listen to ResellerSuspended / ResellerReactivated.
 */
class ResellerStatusService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function suspend(ResellerProfile $profile, User $actor, string $reason): ResellerProfile
    {
        $profile = DB::transaction(function () use ($profile, $actor, $reason): ResellerProfile {
            $profile = ResellerProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            if ($profile->status === Status::Suspended) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'resellers.already_suspended');
            }

            $profile->forceFill([
                'status' => Status::Suspended,
                'suspended_at' => now(),
                'suspended_by' => $actor->id,
                'suspension_reason' => $reason,
            ])->save();

            return $profile;
        });

        $this->audit->record('resellers.suspended', $profile, before: ['status' => Status::Active->value], after: [
            'status' => Status::Suspended->value, 'reason' => $reason,
        ], actor: $actor);
        ResellerSuspended::dispatch($profile);

        return $profile;
    }

    public function reactivate(ResellerProfile $profile, User $actor): ResellerProfile
    {
        $before = null;

        $profile = DB::transaction(function () use ($profile, &$before): ResellerProfile {
            $profile = ResellerProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            if ($profile->status !== Status::Suspended) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'resellers.not_suspended');
            }

            $before = ['status' => Status::Suspended->value, 'reason' => $profile->suspension_reason, 'suspended_at' => $profile->suspended_at?->toIso8601String()];
            // The reason stays in the audit log; the profile row only describes a current suspension.
            $profile->forceFill(['status' => Status::Active, 'suspended_at' => null, 'suspended_by' => null, 'suspension_reason' => null])->save();

            return $profile;
        });

        $this->audit->record('resellers.reactivated', $profile, before: $before ?? [], after: ['status' => Status::Active->value], actor: $actor);
        ResellerReactivated::dispatch($profile);

        return $profile;
    }
}
