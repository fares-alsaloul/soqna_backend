<?php

namespace Modules\Payouts\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Payouts\Enums\PayoutRequestItemStatus as ItemStatus;
use Modules\Payouts\Enums\PayoutRequestStatus as Status;
use Modules\Payouts\Events\PayoutApproved;
use Modules\Payouts\Events\PayoutRejected;
use Modules\Payouts\Models\PayoutRequest;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Wallet\Enums\ResellerWalletTransactionEntryType as Entry;
use Modules\Wallet\Services\LedgerService;

/**
 * Steps 4 and 5: finance approves or rejects a Processing payout (payouts.approve), and the marketer may cancel it
 * before the review (D-122).
 *
 * - Approval only marks "approved, awaiting transfer": nothing is paid, no ledger entry, no commission changes.
 * - Rejection (with a reason) and cancellation give the held amount back (reserved → available) and free the
 *   commission allocations, which return to Available for later payouts.
 * - Nobody reviews their own payout (BR-010).
 */
class PayoutReviewService
{
    public const CANCELLED_BY_RESELLER = 'cancelled_by_reseller';

    public function __construct(private readonly LedgerService $ledger, private readonly AuditLogger $audit) {}

    public function approve(PayoutRequest $payout, User $staff): PayoutRequest
    {
        $payout = DB::transaction(function () use ($payout, $staff): PayoutRequest {
            $payout = $this->lockProcessing($payout, $staff);
            $payout->forceFill(['status' => Status::Approved, 'reviewed_by' => $staff->id, 'reviewed_at' => now()])->save();

            return $payout;
        });

        $this->audit->record('payouts.approved', $payout, actor: $staff);
        PayoutApproved::dispatch($payout);

        return $payout;
    }

    public function reject(PayoutRequest $payout, string $reason, User $staff): PayoutRequest
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['reason' => [__('payouts.reason_required')]]);
        }

        $payout = DB::transaction(function () use ($payout, $reason, $staff): PayoutRequest {
            $payout = $this->lockProcessing($payout, $staff);
            $payout->forceFill(['status' => Status::Rejected, 'reviewed_by' => $staff->id, 'reviewed_at' => now(), 'rejection_reason' => mb_substr($reason, 0, 500)])->save();
            $this->release($payout);

            return $payout;
        });

        $this->audit->record('payouts.rejected', $payout, actor: $staff, meta: ['reason' => $reason]);
        PayoutRejected::dispatch($payout);

        return $payout;
    }

    /** D-122: the marketer cancels before the review; recorded as rejected with a fixed reason. */
    public function cancelByReseller(PayoutRequest $payout, User $user): PayoutRequest
    {
        $payout = DB::transaction(function () use ($payout): PayoutRequest {
            $payout = PayoutRequest::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
            if ($payout->status !== Status::Processing) {
                throw new ApiException('PAYOUT_NOT_APPROVABLE', 409, 'payouts.not_cancellable');
            }
            $payout->forceFill(['status' => Status::Rejected, 'rejection_reason' => self::CANCELLED_BY_RESELLER])->save();
            $this->release($payout);

            return $payout;
        });

        $this->audit->record('payouts.cancelled_by_reseller', $payout, actor: $user);
        PayoutRejected::dispatch($payout);

        return $payout;
    }

    /**
     * Gives the held amount back to the available balance and frees the allocations. Also used when a transfer
     * fails (batch 4, D-15).
     */
    public function release(PayoutRequest $payout): void
    {
        $this->ledger->post($payout->reseller_profile_id, $payout->wallet_currency, Entry::PayoutReleased, 'reserved', 'available',
            (string) $payout->gross_amount, "payout:{$payout->id}:released", ['payout_request_id' => $payout->id]);
        DB::table('payout_request_items')->where('payout_request_id', $payout->id)->where('status', ItemStatus::Reserved->value)
            ->update(['status' => ItemStatus::Released->value, 'updated_at' => now()]);
    }

    private function lockProcessing(PayoutRequest $payout, User $staff): PayoutRequest
    {
        $payout = PayoutRequest::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
        if ($payout->status !== Status::Processing) {
            throw new ApiException('PAYOUT_NOT_APPROVABLE', 409, 'payouts.not_approvable');
        }
        if (ResellerProfile::query()->whereKey($payout->reseller_profile_id)->value('user_id') === $staff->id) {
            throw ApiException::fromCode(ErrorCode::Forbidden); // BR-010: never one's own payout
        }

        return $payout;
    }
}
