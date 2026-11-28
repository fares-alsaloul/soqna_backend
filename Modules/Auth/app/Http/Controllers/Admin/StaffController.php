<?php

namespace Modules\Auth\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Auth\Http\Requests\Admin\StaffRequest;
use Modules\Auth\Http\Requests\Admin\StaffRolesRequest;
use Modules\Auth\Http\Resources\StaffResource;
use Modules\Auth\Services\PermissionService;
use Modules\Auth\Services\StaffAccessService;

/** Staff users and their roles (roles.manage: System Admin only, D-58). */
class StaffController extends Controller
{
    public function __construct(private readonly StaffAccessService $access) {}

    public function index(Request $request): JsonResponse
    {
        $staff = User::query()
            ->whereHas('roles', fn ($q) => $q->whereNotIn('code', PermissionService::NON_STAFF_ROLES))
            ->with('roles')
            ->orderBy('name')
            ->paginate(min(max($request->integer('per_page', 20), 1), 100));

        return ApiResponse::success(StaffResource::collection($staff));
    }

    public function store(StaffRequest $request): JsonResponse
    {
        /** @var list<string> $roles */
        $roles = $request->input('roles');

        $user = $this->access->createStaff(
            $request->string('name')->toString(),
            $request->string('phone')->toString(),
            $request->input('email'),
            $request->string('password')->toString(),
            $roles,
        );

        return ApiResponse::success(new StaffResource($user), status: 201);
    }

    public function updateRoles(StaffRolesRequest $request, User $user): JsonResponse
    {
        /** @var list<string> $roles */
        $roles = $request->input('roles');

        return ApiResponse::success(new StaffResource($this->access->setStaffRoles($user, $roles)));
    }
}
