<?php

namespace Modules\Reels\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Catalog\Http\Resources\PublicPresenter;
use Modules\Catalog\Services\PublicCatalog;
use Modules\Reels\Http\Resources\ReelResource;
use Modules\Reels\Models\Reel;
use Modules\Reels\Services\ReelFeed;

/**
 * Reels in the app (FR-110, FR-112). Browsing is open to guests; liking needs an account.
 * No comments route (D-74). Nothing here records a referral click or changes attribution (BR-199).
 */
class ReelController extends Controller
{
    public function __construct(
        private readonly ReelFeed $feed,
        private readonly PublicCatalog $catalog,
    ) {}

    /** GET /reels: published reels, paginated. ?currency= as in the catalog (D-28). */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['per_page' => ['sometimes', 'integer', 'between:1,30'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $page = $this->feed->visible()->paginate((int) $request->query('per_page', 10));
        $this->prepare($request, $page->getCollection()->all());

        return ApiResponse::success(ReelResource::collection($page));
    }

    /** GET /reels/{reelId} */
    public function show(Request $request, string $reelId): JsonResponse
    {
        $reel = $this->feed->find($reelId);
        $this->prepare($request, [$reel]);

        return ApiResponse::success(new ReelResource($reel));
    }

    /** POST /reels/{reelId}/views: counted once per viewer within the dedup window (D-147). */
    public function view(Request $request, string $reelId): JsonResponse
    {
        $data = $request->validate(['visitor_token' => ['sometimes', 'nullable', 'string', 'max:64']]);
        $counted = $this->feed->view($this->feed->find($reelId), $this->user($request), $data['visitor_token'] ?? null);

        return ApiResponse::success(['counted' => $counted]);
    }

    /** PUT /reels/{reelId}/like: once per user and reel. */
    public function like(Request $request, string $reelId): JsonResponse
    {
        $reel = $this->feed->find($reelId);
        /** @var User $user */
        $user = $request->user();
        $this->feed->like($reel, $user);

        return $this->likeState($reel, true);
    }

    /** DELETE /reels/{reelId}/like */
    public function unlike(Request $request, string $reelId): JsonResponse
    {
        $reel = $this->feed->find($reelId);
        /** @var User $user */
        $user = $request->user();
        $this->feed->unlike($reel, $user);

        return $this->likeState($reel, false);
    }

    /** POST /reels/{reelId}/shares: the share counter (D-146). */
    public function share(string $reelId): JsonResponse
    {
        return ApiResponse::success(['share_count' => $this->feed->share($this->feed->find($reelId))]);
    }

    /** @param  list<Reel>  $reels */
    private function prepare(Request $request, array $reels): void
    {
        $currency = $this->catalog->currency($request);
        $request->attributes->set(PublicPresenter::CURRENCY_ATTRIBUTE, $currency);
        $request->attributes->set(ReelResource::PRODUCTS, $this->feed->products($reels, $currency->code));
        $request->attributes->set(ReelResource::LIKED, $this->feed->likedBy($this->user($request), array_map(fn (Reel $r): int => $r->id, $reels)));
    }

    private function likeState(Reel $reel, bool $liked): JsonResponse
    {
        return ApiResponse::success(['liked' => $liked, 'likes_count' => $reel->reelLikes()->count()]);
    }

    private function user(Request $request): ?User
    {
        $user = $request->user('sanctum');

        return $user instanceof User ? $user : null;
    }
}
