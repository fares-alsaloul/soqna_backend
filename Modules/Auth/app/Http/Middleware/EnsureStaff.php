<?php

namespace Modules\Auth\Http\Middleware;

use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Api\ApiException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Auth\Services\PermissionService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin panel routes: the signed-in user must hold an admin role and be active (BR-018).
 * Alias: "staff".
 */
class EnsureStaff
{
    public function __construct(private readonly PermissionService $permissions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $this->permissions->isStaff($user)) {
            throw new ApiException('ADMIN_ACCESS_DENIED', 403, 'auth.admin_access_denied');
        }

        // The admin panel uses the session cookie only (D-41). A mobile-app token, even a staff member's, is refused,
        // so admin actions always go through the CSRF-protected session.
        if (! Auth::guard('web')->check()) {
            throw new ApiException('ADMIN_ACCESS_DENIED', 403, 'auth.admin_access_denied');
        }

        if ($user->status === UserStatus::Suspended) {
            throw new ApiException('ACCOUNT_SUSPENDED', 403, 'auth.account_suspended');
        }

        return $next($request);
    }
}
