<?php

namespace Modules\Resellers\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Modules\Resellers\Http\Requests\ApplicationRequest;
use Modules\Resellers\Http\Resources\ApplicationResource;
use Modules\Resellers\Services\ResellerApplicationService;

/** The signed-in user's own marketer application. Always scoped to the current user. */
class ApplicationController extends Controller
{
    public function __construct(private readonly ResellerApplicationService $applications) {}

    public function store(ApplicationRequest $request): JsonResponse
    {
        $application = $this->applications->submit($this->user($request), $request->fields(), $this->file($request));

        return ApiResponse::success(new ApplicationResource($application), status: 201);
    }

    public function current(Request $request): JsonResponse
    {
        $application = $this->applications->latest($this->user($request))
            ?? throw ApiException::fromCode(ErrorCode::NotFound);

        return ApiResponse::success(new ApplicationResource($application));
    }

    public function resubmit(ApplicationRequest $request): JsonResponse
    {
        $application = $this->applications->resubmit($this->user($request), $request->fields(), $this->file($request));

        return ApiResponse::success(new ApplicationResource($application));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function file(Request $request): ?UploadedFile
    {
        $file = $request->file('id_proof');

        return $file instanceof UploadedFile ? $file : null;
    }
}
