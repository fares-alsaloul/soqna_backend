<?php

namespace Modules\Reviews\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Product;
use Modules\Reviews\Enums\ProductReviewStatus;
use Modules\Reviews\Models\ProductReview;
use Modules\Reviews\Services\ModerationService;
use Modules\Reviews\Services\ReviewService;

/** Reviews: buyers write (D-51); anyone reads the visible ones with the reviewer's first name only (D-134). */
class ReviewController extends Controller
{
    public function __construct(private readonly ReviewService $reviews) {}

    /** POST /order-items/{orderItemId}/review: create, or edit one's own review of that line. */
    public function upsert(Request $request, int $orderItemId): JsonResponse
    {
        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['sometimes', 'nullable', 'string', 'max:4000'],
        ]);
        /** @var User $user */
        $user = $request->user();

        $result = $this->reviews->upsert($orderItemId, $user, (int) $data['rating'], $data['comment'] ?? null);

        return ApiResponse::success(self::present($result['review']), status: $result['created'] ? 201 : 200);
    }

    /** GET /products/{productSlug}/reviews: visible reviews, newest first, with the product's average and count. */
    public function index(Request $request, string $productSlug): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'between:1,50']]);
        $product = Product::query()->where('slug', $productSlug)->where('status', ProductStatus::Active)->firstOrFail();

        $page = ProductReview::query()->where('product_id', $product->id)->where('status', ProductReviewStatus::Visible)
            ->orderByDesc('created_at')->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 20));
        $names = DB::table('users')->whereIn('id', $page->getCollection()->pluck('user_id'))->pluck('name', 'id');
        $page->setCollection($page->getCollection()->map(fn (ProductReview $r) => self::present($r, (string) ($names[$r->user_id] ?? ''))));

        $response = ApiResponse::success(JsonResource::collection($page));
        $payload = (array) $response->getData(true);
        $payload['meta']['rating'] = $this->reviews->summary($product->id); // average and count of visible reviews

        return $response->setData($payload);
    }

    /** POST /reviews/{reviewId}/reports: anyone signed in except the author, once, with a reason (D-136). */
    public function report(Request $request, int $reviewId, ModerationService $moderation): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        /** @var User $user */
        $user = $request->user();

        $report = $moderation->report(ProductReview::query()->findOrFail($reviewId), $user, (string) $data['reason']);

        return ApiResponse::success(['id' => $report->id, 'status' => $report->status->value], status: 201);
    }

    /** @return array<string, mixed> */
    public static function present(ProductReview $review, ?string $name = null): array
    {
        return [
            'id' => $review->id,
            'rating' => $review->rating,
            'comment' => $review->comment,
            'reviewer' => ReviewService::displayName($name ?? (string) DB::table('users')->where('id', $review->user_id)->value('name')),
            'edited' => $review->updated_at !== null && $review->updated_at->gt($review->created_at),
            'created_at' => $review->created_at->toIso8601String(),
        ];
    }
}
