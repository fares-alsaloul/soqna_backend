<?php

namespace Modules\Auth\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Modules\Auth\Http\Requests\Admin\RoleRequest;
use Modules\Auth\Http\Resources\RoleResource;
use Modules\Auth\Models\Permission;
use Modules\Auth\Models\Role;
use Modules\Auth\Services\StaffAccessService;

/** Roles and the permission catalog (roles.manage: System Admin only, D-58). */
class RoleController extends Controller
{
    public function __construct(private readonly StaffAccessService $access) {}

    public function index(): JsonResponse
    {
        return ApiResponse::success(RoleResource::collection(Role::query()->with('permissions')->orderBy('id')->get()));
    }

    public function store(RoleRequest $request): JsonResponse
    {
        /** @var list<string> $permissions */
        $permissions = $request->input('permissions', []);

        $role = $this->access->createRole(
            $request->string('code')->toString(),
            $request->string('name')->toString(),
            $request->input('description'),
            $permissions,
        );

        return ApiResponse::success(new RoleResource($role), status: 201);
    }

    public function update(RoleRequest $request, Role $role): JsonResponse
    {
        /** @var list<string>|null $permissions */
        $permissions = $request->has('permissions') ? $request->input('permissions') : null;

        $role = $this->access->updateRole(
            $role,
            $request->has('name') ? $request->string('name')->toString() : null,
            $request->input('description'),
            $permissions,
        );

        return ApiResponse::success(new RoleResource($role));
    }

    public function permissions(): JsonResponse
    {
        return ApiResponse::success(Permission::query()->orderBy('code')->get(['code', 'description']));
    }
}
