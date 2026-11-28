<?php

namespace Modules\Resellers\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Http\Resources\Admin\AdminApplicationResource;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Services\ResellerReviewService;

/** Marketer applications in the admin panel (reseller_applications.review). */
class ApplicationReviewController extends Controller
{
    private const ID_PROOF_LINK_MINUTES = 5;

    public function __construct(
        private readonly ResellerReviewService $review,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::enum(ResellerApplicationStatus::class)],
            'q' => ['sometimes', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = ResellerApplication::query()
            ->with('user')
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(isset($filters['q']), function ($q) use ($filters): void {
                $term = '%'.addcslashes((string) $filters['q'], '%_\\').'%';
                $q->where(fn ($w) => $w->where('full_name', 'like', $term)->orWhere('phone', 'like', $term)->orWhere('city', 'like', $term));
            })
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return ApiResponse::success(AdminApplicationResource::collection($page));
    }

    public function show(ResellerApplication $application): JsonResponse
    {
        $application->load('user');
        $history = ResellerApplication::query()
            ->where('user_id', $application->user_id)
            ->whereKeyNot($application->id)
            ->orderByDesc('id')
            ->get(['public_id', 'status', 'review_note', 'reviewed_at', 'created_at'])
            ->map(fn (ResellerApplication $a) => [
                'id' => $a->public_id,
                'status' => $a->status->value,
                'review_note' => $a->review_note,
                'reviewed_at' => $a->reviewed_at?->toIso8601String(),
                'created_at' => $a->created_at->toIso8601String(),
            ])->all();

        return ApiResponse::success((new AdminApplicationResource($application))->additional(['history' => $history]));
    }

    /** approve | reject (reason required) | request_changes (note required). */
    public function decide(Request $request, ResellerApplication $application): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject', 'request_changes'])],
            'note' => ['required_unless:decision,approve', 'nullable', 'string', 'max:500'],
        ]);

        $reviewer = $this->reviewer($request);
        $note = isset($data['note']) ? trim((string) $data['note']) : null;
        if ($data['decision'] !== 'approve' && ($note === null || $note === '')) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['note' => [__('resellers.note_required')]]);
        }

        $application = match ($data['decision']) {
            'approve' => $this->review->approve($application, $reviewer, $note === '' ? null : $note),
            'reject' => $this->review->reject($application, $reviewer, (string) $note),
            'request_changes' => $this->review->requestChanges($application, $reviewer, (string) $note),
            default => throw ApiException::fromCode(ErrorCode::ValidationFailed),
        };

        return ApiResponse::success(new AdminApplicationResource($application->load('user')));
    }

    public function allowReapply(Request $request, ResellerApplication $application): JsonResponse
    {
        $application = $this->review->allowReapplyNow($application, $this->reviewer($request));

        return ApiResponse::success(new AdminApplicationResource($application->load('user')));
    }

    /** A signed link valid for a few minutes. The file is never on a public disk or URL. */
    public function idProof(Request $request, ResellerApplication $application): JsonResponse
    {
        $file = $application->idProofFile ?? throw ApiException::fromCode(ErrorCode::NotFound);
        $expiresAt = now()->addMinutes(self::ID_PROOF_LINK_MINUTES);

        $url = Storage::disk($file->disk)->temporaryUrl($file->path, $expiresAt);
        $this->audit->record('reseller_applications.id_proof_viewed', $application, actor: $this->reviewer($request));

        return ApiResponse::success([
            'url' => $url,
            'mime_type' => $file->mime_type,
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
    }

    private function reviewer(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
