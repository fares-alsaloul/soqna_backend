<?php

namespace Modules\SpecialRequests\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\SpecialRequests\Http\Requests\SubmitSpecialRequest;
use Modules\SpecialRequests\Http\Resources\SpecialRequestResource;
use Modules\SpecialRequests\Models\SpecialRequest;
use Modules\SpecialRequests\Services\SpecialRequestService;

/** The customer's own special requests (FR-114, FR-115). Owner-only: another user's request is 404. */
class SpecialRequestController extends Controller
{
    private const WITH = ['specialRequestImages', 'specialRequestOffers', 'specialRequestStatusHistories', 'product'];

    public function __construct(private readonly SpecialRequestService $service) {}

    /** POST /special-requests */
    public function store(SubmitSpecialRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $special = $this->service->submit($user, $request->validated('description'), $request->images());

        return ApiResponse::success(new SpecialRequestResource($special->load(self::WITH)), status: 201);
    }

    /** GET /special-requests: newest first, paginated. */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $page = SpecialRequest::query()->where('user_id', $user->id)->with(self::WITH)
            ->orderByDesc('id')->paginate(min(max((int) $request->query('per_page', 20), 1), 50));

        return ApiResponse::success(SpecialRequestResource::collection($page));
    }

    /** GET /special-requests/{specialRequestId} */
    public function show(Request $request, string $specialRequestId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success(new SpecialRequestResource($this->service->own($user, $specialRequestId)->load(self::WITH)));
    }

    /** POST /special-requests/{specialRequestId}/offer/accept: no deposit (D-76); 409 once the deadline has passed. */
    public function accept(Request $request, string $specialRequestId): JsonResponse
    {
        return $this->respond($request, $specialRequestId, true);
    }

    /** POST /special-requests/{specialRequestId}/offer/decline */
    public function decline(Request $request, string $specialRequestId): JsonResponse
    {
        return $this->respond($request, $specialRequestId, false);
    }

    private function respond(Request $request, string $specialRequestId, bool $accept): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $special = $this->service->respond($user, $this->service->own($user, $specialRequestId), $accept);

        return ApiResponse::success(new SpecialRequestResource($special->load(self::WITH)));
    }

    /** POST /special-requests/{specialRequestId}/cancel: before an offer only. */
    public function cancel(Request $request, string $specialRequestId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $special = $this->service->cancel($user, $this->service->own($user, $specialRequestId));

        return ApiResponse::success(new SpecialRequestResource($special->load(self::WITH)));
    }
}
