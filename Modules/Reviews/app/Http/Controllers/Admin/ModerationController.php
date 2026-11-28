<?php

namespace Modules\Reviews\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Reviews\Enums\ReviewReportStatus;
use Modules\Reviews\Models\ProductReview;
use Modules\Reviews\Models\ReviewReport;
use Modules\Reviews\Services\ModerationService;

/** Review moderation in the admin panel (reviews.moderate: store admin, customer service). */
class ModerationController extends Controller
{
    public function __construct(private readonly ModerationService $moderation) {}

    public function reports(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::enum(ReviewReportStatus::class)],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = ReviewReport::query()
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->orderByRaw("status = 'open' desc")->orderBy('id')
            ->paginate((int) ($data['per_page'] ?? 20));
        $page->setCollection($page->getCollection()->map(fn (ReviewReport $r) => $this->present($r)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    public function resolve(Request $request, int $reportId): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['dismiss', 'hide'])]]);

        $report = $this->moderation->resolve(ReviewReport::query()->findOrFail($reportId), $data['decision'] === 'hide', $this->staff($request));

        return ApiResponse::success($this->present($report));
    }

    public function hide(Request $request, int $reviewId): JsonResponse
    {
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);

        $review = $this->moderation->hide(ProductReview::query()->findOrFail($reviewId), $data['reason'] ?? null, $this->staff($request));

        return ApiResponse::success(['id' => $review->id, 'status' => $review->status->value]);
    }

    /** @return array<string, mixed> */
    private function present(ReviewReport $report): array
    {
        $review = DB::table('product_reviews as r')->join('products as p', 'p.id', '=', 'r.product_id')->join('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.id', $report->review_id)->first(['r.id', 'r.rating', 'r.comment', 'r.status', 'p.public_id as product_id', 'p.slug', 'u.public_id as author_id', 'u.name as author_name']);

        return [
            'id' => $report->id,
            'status' => $report->status->value,
            'reason' => $report->reason,
            'reported_by' => DB::table('users')->where('id', $report->reported_by)->value('public_id'),
            'handled_by' => $report->handled_by,
            'handled_at' => $report->handled_at?->toIso8601String(),
            'created_at' => $report->created_at->toIso8601String(),
            'review' => $review === null ? null : [
                'id' => (int) $review->id, 'rating' => (int) $review->rating, 'comment' => $review->comment, 'status' => $review->status,
                'product' => ['id' => $review->product_id, 'slug' => $review->slug],
                'author' => ['id' => $review->author_id, 'name' => $review->author_name],
            ],
        ];
    }

    private function staff(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
