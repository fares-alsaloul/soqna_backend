<?php

namespace Modules\Resellers\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Auth\Models\Role;
use Modules\Auth\Services\PermissionService;
use Modules\Resellers\Enums\ResellerApplicationStatus as Status;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Events\ResellerApplicationApproved;
use Modules\Resellers\Events\ResellerApplicationChangesRequested;
use Modules\Resellers\Events\ResellerApplicationRejected;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Settings\Services\StoreSettings;

/**
 * Admin review of marketer applications (state machine §1). Only pending applications are decided.
 * Approval creates the active profile and grants the reseller role in one transaction.
 */
class ResellerReviewService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PermissionService $permissions,
    ) {}

    public function approve(ResellerApplication $application, User $reviewer, ?string $note): ResellerApplication
    {
        $application = DB::transaction(function () use ($application, $reviewer, $note): ResellerApplication {
            $application = $this->lockPending($application);

            $application->forceFill([
                'status' => Status::Approved,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_note' => $note,
            ])->save();

            $profile = new ResellerProfile;
            $profile->forceFill([
                'user_id' => $application->user_id,
                'application_id' => $application->id,
                'status' => ResellerProfileStatus::Active,
                'approved_at' => now(),
            ])->save();

            // The marketer keeps the customer role and can still shop from the same account (D-07).
            $role = Role::query()->where('code', 'reseller')->firstOrFail();
            DB::table('user_roles')->insertOrIgnore([
                'user_id' => $application->user_id,
                'role_id' => $role->id,
                'assigned_by' => $reviewer->id,
                'created_at' => now(),
            ]);

            return $application;
        });

        $this->permissions->flush();
        $this->audit->record('reseller_applications.approved', $application, before: ['status' => Status::Pending->value], after: ['status' => Status::Approved->value], actor: $reviewer);
        ResellerApplicationApproved::dispatch($application);

        return $application;
    }

    public function reject(ResellerApplication $application, User $reviewer, string $reason): ResellerApplication
    {
        $days = $this->reapplyAfterDays();

        $application = DB::transaction(function () use ($application, $reviewer, $reason, $days): ResellerApplication {
            $application = $this->lockPending($application);
            $application->forceFill([
                'status' => Status::Rejected,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_note' => $reason,
                'reapply_allowed_at' => now()->addDays($days),
            ])->save();

            return $application;
        });

        $this->audit->record('reseller_applications.rejected', $application, before: ['status' => Status::Pending->value], after: [
            'status' => Status::Rejected->value, 'reason' => $reason, 'reapply_allowed_at' => $application->reapply_allowed_at?->toIso8601String(),
        ], actor: $reviewer);
        ResellerApplicationRejected::dispatch($application);

        return $application;
    }

    public function requestChanges(ResellerApplication $application, User $reviewer, string $note): ResellerApplication
    {
        $application = DB::transaction(function () use ($application, $reviewer, $note): ResellerApplication {
            $application = $this->lockPending($application);
            $application->forceFill([
                'status' => Status::ChangesRequested,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_note' => $note,
            ])->save();

            return $application;
        });

        $this->audit->record('reseller_applications.changes_requested', $application, before: ['status' => Status::Pending->value], after: [
            'status' => Status::ChangesRequested->value, 'note' => $note,
        ], actor: $reviewer);
        ResellerApplicationChangesRequested::dispatch($application);

        return $application;
    }

    /** Lets a rejected applicant apply again now, before the waiting period ends (BR-186, "or earlier by an admin decision"). */
    public function allowReapplyNow(ResellerApplication $application, User $reviewer): ResellerApplication
    {
        if ($application->status !== Status::Rejected) {
            throw ApiException::fromCode(ErrorCode::ConflictState);
        }

        $before = $application->reapply_allowed_at?->toIso8601String();
        $application->forceFill(['reapply_allowed_at' => now()])->save();
        $this->audit->record('reseller_applications.reapply_allowed', $application, before: ['reapply_allowed_at' => $before], after: [
            'reapply_allowed_at' => $application->reapply_allowed_at?->toIso8601String(),
        ], actor: $reviewer);

        return $application;
    }

    private function lockPending(ResellerApplication $application): ResellerApplication
    {
        $locked = ResellerApplication::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== Status::Pending) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'resellers.not_pending');
        }

        return $locked;
    }

    private function reapplyAfterDays(): int
    {
        return max(0, app(StoreSettings::class)->int('resellers.reapply_after_days') ?? 7); // D-34
    }
}
