<?php

namespace Modules\Auth\Http\Middleware;

use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires a role-level permission from docs/security/permissions-matrix.md.
 * Usage: ->middleware('permission:payouts.approve'). Checked in Laravel, never trusted from the client (BR-015).
 */
class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        if (! Gate::forUser($request->user())->allows($permission)) {
            throw ApiException::fromCode(ErrorCode::Forbidden);
        }

        return $next($request);
    }
}
