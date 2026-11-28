<?php

namespace Modules\Auth\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Auth\Http\Requests\LoginRequest;
use Modules\Auth\Services\AuthService;
use Modules\Auth\Services\PermissionService;

/**
 * Admin panel sign-in with a session cookie (Sanctum SPA, D-41): the panel first calls
 * GET /sanctum/csrf-cookie, then sends X-XSRF-TOKEN with every request. CORS allows only FRONTEND_URL.
 */
class AdminAuthController extends Controller
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        // Session cookies exist only for requests from the admin panel's origin (SANCTUM_STATEFUL_DOMAINS).
        if (! $request->hasSession()) {
            throw ApiException::fromCode(ErrorCode::Forbidden);
        }

        $user = $this->auth->attempt(
            $request->string('phone')->toString(),
            $request->string('password')->toString(),
            'admin.login',
        );

        // Checked after a correct password, so the panel does not reveal which numbers are customers.
        if (! $this->permissions->isStaff($user)) {
            $this->audit->record('admin.login.denied', $user, actor: $user);

            throw new ApiException('ADMIN_ACCESS_DENIED', 403, 'auth.admin_access_denied');
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return ApiResponse::success($this->staffPayload($user), __('auth.logged_in'));
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $this->audit->record('admin.logout', $user, actor: $user);

        return ApiResponse::success(message: __('auth.logged_out'));
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success($this->staffPayload($user));
    }

    /** @return array<string, mixed> */
    private function staffPayload(User $user): array
    {
        return [
            'id' => $user->public_id,
            'name' => $user->name,
            'phone' => $user->phone,
            'preferred_locale' => $user->preferred_locale,
            'roles' => $this->permissions->rolesFor($user),
            // For showing or hiding UI only; every endpoint re-checks permissions in Laravel (BR-015).
            'permissions' => $this->permissions->permissionsFor($user),
        ];
    }
}
