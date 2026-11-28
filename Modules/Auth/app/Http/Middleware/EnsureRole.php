<?php

namespace Modules\Auth\Http\Middleware;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Closure;
use Illuminate\Http\Request;
use Modules\Auth\Services\PermissionService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires one of the given role codes. Usage: ->middleware('role:reseller').
 * App-side roles (customer, reseller) use this; admin endpoints use permission: instead (D-58).
 */
class EnsureRole
{
    public function __construct(private readonly PermissionService $permissions) {}

    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user instanceof User || array_intersect($roles, $this->permissions->rolesFor($user)) === []) {
            throw ApiException::fromCode(ErrorCode::Forbidden);
        }

        return $next($request);
    }
}
