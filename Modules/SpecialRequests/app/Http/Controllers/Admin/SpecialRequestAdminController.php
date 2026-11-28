<?php

namespace Modules\SpecialRequests\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Audit\Contracts\AuditLogger;
use Modules\SpecialRequests\Enums\SpecialRequestStatus;
use Modules\SpecialRequests\Http\Resources\AdminSpecialRequestResource;
use Modules\SpecialRequests\Models\SpecialRequest;
use Modules\SpecialRequests\Models\SpecialRequestImage;
use Modules\SpecialRequests\Services\SpecialRequestAdminService;

/** Special requests in the admin panel (FR-116, FR-117). Every route needs special_requests.manage (BR-197). */
class SpecialRequestAdminController extends Controller
{
    private const IMAGE_LINK_MINUTES = 5;

    private const WITH = ['user', 'assignedTo', 'specialRequestImages.file', 'specialRequestOffers', 'specialRequestStatusHistories', 'product'];

    public function __construct(
        private readonly SpecialRequestAdminService $service,
        private readonly AuditLogger $audit,
    ) {}

    /** GET /admin/special-requests: oldest first (a queue), filters status and assigned (me, unassigned or a staff id). */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::enum(SpecialRequestStatus::class)],
            'assigned' => ['sometimes', 'string', 'regex:/^(me|unassigned|\d+)$/'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = SpecialRequest::query()->with(self::WITH)->orderBy('id');
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        match ($filters['assigned'] ?? null) {
            null => null,
            'me' => $query->where('assigned_to', $this->staff($request)->id),
            'unassigned' => $query->whereNull('assigned_to'),
            default => $query->where('assigned_to', (int) $filters['assigned']),
        };

        return ApiResponse::success(AdminSpecialRequestResource::collection($query->paginate((int) ($filters['per_page'] ?? 20))));
    }

    /** GET /admin/special-requests/{specialRequestId} */
    public function show(string $specialRequestId): JsonResponse
    {
        return ApiResponse::success(new AdminSpecialRequestResource($this->service->find($specialRequestId)->load(self::WITH)));
    }

    /** GET /admin/special-requests/{specialRequestId}/images/{imageId}: a signed link valid for a few minutes, audited. */
    public function image(Request $request, string $specialRequestId, int $imageId): JsonResponse
    {
        $special = $this->service->find($specialRequestId);
        $image = SpecialRequestImage::query()->with('file')->where('special_request_id', $special->id)->whereKey($imageId)->first()
            ?? throw ApiException::fromCode(ErrorCode::NotFound);
        $expiresAt = now()->addMinutes(self::IMAGE_LINK_MINUTES);

        $url = Storage::disk($image->file->disk)->temporaryUrl($image->file->path, $expiresAt);
        $this->audit->record('special_requests.image_viewed', $special, after: ['image_id' => $image->id], actor: $this->staff($request));

        return ApiResponse::success(['url' => $url, 'mime_type' => $image->file->mime_type, 'expires_at' => $expiresAt->toIso8601String()]);
    }

    /**
     * POST /admin/special-requests/{specialRequestId}/assign. The assignee is the staff member's public id, as the
     * panel knows it from /admin/me and /admin/staff; the internal numeric id is still accepted for older callers.
     */
    public function assign(Request $request, string $specialRequestId): JsonResponse
    {
        $data = $request->validate(['assignee_id' => ['required', 'regex:/^(\d{1,20}|[0-9A-HJKMNP-TV-Z]{26})$/']]);
        $value = (string) $data['assignee_id'];
        $assignee = (ctype_digit($value)
            ? User::query()->whereKey((int) $value)
            : User::query()->where('public_id', $value))->first()
            ?? throw ValidationException::withMessages(['assignee_id' => [__('validation.exists', ['attribute' => 'assignee_id'])]]);
        $special = $this->service->assign($this->service->find($specialRequestId), $assignee, $this->staff($request));

        return ApiResponse::success(new AdminSpecialRequestResource($special->load(self::WITH)));
    }

    /** POST /admin/special-requests/{specialRequestId}/offers: by the assigned staff member, from in_review. */
    public function offer(Request $request, string $specialRequestId): JsonResponse
    {
        $data = $request->validate([
            'price' => ['required', 'numeric', 'gt:0', 'max:9999999999999999'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3'],
            'availability_days' => ['required', 'integer', 'min:1', 'max:365'],
            'response_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:30'],
        ]);
        $special = $this->service->offer($this->service->find($specialRequestId), $data, $this->staff($request));

        return ApiResponse::success(new AdminSpecialRequestResource($special->load(self::WITH)), status: 201);
    }

    /**
     * POST /admin/special-requests/{specialRequestId}/status:
     * "unavailable" with a note (assignee, in review), or "fulfilled" with an existing active product (accepted only).
     */
    public function status(Request $request, string $specialRequestId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([SpecialRequestStatus::Unavailable->value, SpecialRequestStatus::Fulfilled->value])],
            'note' => ['required_if:status,unavailable', 'nullable', 'string', 'max:1000'],
            'product_id' => ['required_if:status,fulfilled', 'nullable', 'string', 'size:26'],
        ]);
        if ($data['status'] === SpecialRequestStatus::Fulfilled->value) {
            $special = $this->service->fulfil($this->service->find($specialRequestId), (string) $data['product_id'], $this->staff($request));

            return ApiResponse::success(new AdminSpecialRequestResource($special->load(self::WITH)));
        }
        $data['note'] = (string) $data['note'];
        $note = trim(strip_tags($data['note']));
        if ($note === '') {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'special_requests.note_required', errors: ['note' => [__('special_requests.note_required')]]);
        }
        $special = $this->service->markUnavailable($this->service->find($specialRequestId), $note, $this->staff($request));

        return ApiResponse::success(new AdminSpecialRequestResource($special->load(self::WITH)));
    }

    private function staff(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
