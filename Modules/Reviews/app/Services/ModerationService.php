<?php

namespace Modules\Reviews\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Catalog\Support\ProductCacheVersion;
use Modules\Notifications\Services\Notifier;
use Modules\Reviews\Enums\ProductReviewStatus as ReviewStatus;
use Modules\Reviews\Enums\ReviewReportStatus as ReportStatus;
use Modules\Reviews\Models\ProductReview;
use Modules\Reviews\Models\ReviewReport;

/**
 * Reports and moderation (D-51, D-136). Reviews are visible at once; anyone signed in except the author may
 * report one, once, with a reason. Moderators (reviews.moderate) dismiss the report or hide the review. There is
 * no automatic hiding by number of reports. Hiding closes every open report on that review and refreshes the
 * product's rating (D-133). Audited.
 */
class ModerationService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function report(ProductReview $review, User $user, string $reason): ReviewReport
    {
        $reason = trim(ReviewService::clean($reason) ?? '');
        if ($reason === '') {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['reason' => [__('reviews.reason_required')]]);
        }
        if ($review->user_id === $user->id) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'reviews.own_review');
        }
        if ($review->status !== ReviewStatus::Visible) {
            throw ApiException::fromCode(ErrorCode::NotFound);
        }

        $report = new ReviewReport;
        $report->forceFill(['review_id' => $review->id, 'reported_by' => $user->id, 'reason' => mb_substr($reason, 0, 500), 'status' => ReportStatus::Open, 'created_at' => now()]);
        try {
            $report->save();
        } catch (UniqueConstraintViolationException) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'reviews.already_reported');
        }
        // D-167: the moderators are told of a new report.
        app(Notifier::class)->notifyPermission('reviews.moderate', 'staff_review_reported', [],
            ['screen' => 'admin_reviews'], "staff:review-report:{$report->id}");

        return $report;
    }

    /** dismiss keeps the review; hide hides it and closes all its open reports. */
    public function resolve(ReviewReport $report, bool $hide, User $staff): ReviewReport
    {
        $report = DB::transaction(function () use ($report, $hide, $staff): ReviewReport {
            $report = ReviewReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();
            if ($report->status !== ReportStatus::Open) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'reviews.report_closed');
            }
            if ($hide) {
                $this->hideReview(ProductReview::query()->findOrFail($report->review_id), $staff);
            } else {
                $report->forceFill(['status' => ReportStatus::Dismissed, 'handled_by' => $staff->id, 'handled_at' => now()])->save();
            }

            return $report->refresh();
        });

        $this->audit->record($hide ? 'reviews.report_actioned' : 'reviews.report_dismissed', $report, actor: $staff);

        return $report;
    }

    public function hide(ProductReview $review, ?string $reason, User $staff): ProductReview
    {
        DB::transaction(fn () => $this->hideReview($review, $staff));
        $this->audit->record('reviews.hidden', $review, after: ['reason' => $reason], actor: $staff);

        return $review->refresh();
    }

    private function hideReview(ProductReview $review, User $staff): void
    {
        $review = ProductReview::query()->whereKey($review->id)->lockForUpdate()->firstOrFail();
        if ($review->status !== ReviewStatus::Hidden) {
            $review->forceFill(['status' => ReviewStatus::Hidden])->save();
        }
        ReviewReport::query()->where('review_id', $review->id)->where('status', ReportStatus::Open)
            ->update(['status' => ReportStatus::Actioned->value, 'handled_by' => $staff->id, 'handled_at' => now()]);
        ProductCacheVersion::bump($review->product_id); // the rating counts visible reviews only
    }
}
