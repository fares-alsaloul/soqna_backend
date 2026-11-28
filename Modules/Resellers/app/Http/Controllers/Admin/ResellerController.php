<?php

namespace Modules\Resellers\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Http\Resources\Admin\AdminResellerResource;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Resellers\Services\ResellerStatusService;

/**
 * Marketers in the admin panel: resellers.view to read, resellers.manage to suspend or reactivate.
 * {resellerId} is the marketer's account public id.
 */
class ResellerController extends Controller
{
    public function __construct(private readonly ResellerStatusService $status) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::enum(ResellerProfileStatus::class)],
            'q' => ['sometimes', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = ResellerProfile::query()
            ->with(['user', 'application'])
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['q']), function ($q) use ($filters): void {
                $term = '%'.addcslashes((string) $filters['q'], '%_\\').'%';
                $q->whereHas('user', fn ($u) => $u->where('name', 'like', $term)->orWhere('phone', 'like', $term));
            })
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return ApiResponse::success(AdminResellerResource::collection($page));
    }

    public function show(string $resellerId): JsonResponse
    {
        return ApiResponse::success(new AdminResellerResource($this->profile($resellerId)));
    }

    public function suspend(Request $request, string $resellerId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $reason = trim((string) $data['reason']);
        if ($reason === '') {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['reason' => [__('resellers.reason_required')]]);
        }

        $profile = $this->status->suspend($this->profile($resellerId), $this->actor($request), $reason);

        return ApiResponse::success(new AdminResellerResource($profile->load(['user', 'application'])));
    }

    public function reactivate(Request $request, string $resellerId): JsonResponse
    {
        $profile = $this->status->reactivate($this->profile($resellerId), $this->actor($request));

        return ApiResponse::success(new AdminResellerResource($profile->load(['user', 'application'])));
    }

    private function profile(string $resellerId): ResellerProfile
    {
        return ResellerProfile::query()
            ->with(['user', 'application'])
            ->whereHas('user', fn ($q) => $q->where('public_id', $resellerId))
            ->firstOrFail();
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
