<?php

namespace Modules\Reels\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Modules\Reels\Enums\ReelStatus;
use Modules\Reels\Http\Requests\UploadReelRequest;
use Modules\Reels\Http\Resources\AdminReelResource;
use Modules\Reels\Models\Reel;
use Modules\Reels\Services\ReelService;

/** Reels in the admin panel (FR-109, FR-111). Every route needs reels.manage (D-73, BR-200). */
class ReelAdminController extends Controller
{
    public const WITH = ['reelProducts.product'];

    public function __construct(private readonly ReelService $reels) {}

    /** POST /admin/reels: a new draft. */
    public function store(UploadReelRequest $request): JsonResponse
    {
        /** @var User $staff */
        $staff = $request->user();
        /** @var UploadedFile $video */
        $video = $request->file('video');
        /** @var UploadedFile $thumbnail */
        $thumbnail = $request->file('thumbnail');
        /** @var list<string> $productIds */
        $productIds = array_values($request->validated('product_ids'));

        $reel = $this->reels->upload($staff, $video, (int) $request->durationSeconds, $thumbnail, $productIds,
            $request->validated('primary_product_id'), (int) ($request->validated('sort_order') ?? 0));

        return ApiResponse::success(new AdminReelResource($this->load($reel)), status: 201);
    }

    /** GET /admin/reels: sort_order, then newest published; filters status and product. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::enum(ReelStatus::class)],
            'product_id' => ['sometimes', 'string', 'size:26'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = Reel::query()->with(self::WITH)->withCount(['reelViews', 'reelLikes'])
            ->orderBy('sort_order')->orderByDesc('published_at')->orderByDesc('id');
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['product_id'])) {
            $query->whereHas('reelProducts.product', fn ($q) => $q->where('public_id', $filters['product_id']));
        }

        return ApiResponse::success(AdminReelResource::collection($query->paginate((int) ($filters['per_page'] ?? 20))));
    }

    /** GET /admin/reels/{reelId} */
    public function show(string $reelId): JsonResponse
    {
        return ApiResponse::success(new AdminReelResource($this->load($this->find($reelId))));
    }

    /** PATCH /admin/reels/{reelId}: sort order, products, publish, hide or archive (state machine §12). */
    public function update(Request $request, string $reelId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in([ReelStatus::Published->value, ReelStatus::Hidden->value, ReelStatus::Archived->value])],
            'sort_order' => ['sometimes', 'integer', 'min:-100000', 'max:100000'],
            'product_ids' => ['sometimes', 'array', 'min:1', 'max:10'],
            'product_ids.*' => ['required', 'string', 'size:26', 'distinct'],
            'primary_product_id' => ['sometimes', 'string', 'size:26'],
        ]);
        /** @var User $staff */
        $staff = $request->user();

        return ApiResponse::success(new AdminReelResource($this->load($this->reels->update($this->find($reelId), $data, $staff))));
    }

    private function find(string $reelId): Reel
    {
        return Reel::query()->where('public_id', $reelId)->first() ?? throw ApiException::fromCode(ErrorCode::NotFound);
    }

    private function load(Reel $reel): Reel
    {
        return $reel->load(self::WITH)->loadCount(['reelViews', 'reelLikes']);
    }
}
