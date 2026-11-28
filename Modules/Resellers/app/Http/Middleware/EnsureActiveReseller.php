<?php

namespace Modules\Resellers\Http\Middleware;

use App\Models\User;
use App\Support\Api\ApiException;
use Closure;
use Illuminate\Http\Request;
use Modules\Resellers\Services\ResellerEligibility;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marketer area: only an approved, active marketer (ResellerEligibility). Usage: ->middleware('reseller.active').
 * A suspended marketer gets 403 here but can still shop as a customer (D-07).
 */
class EnsureActiveReseller
{
    public function __construct(private readonly ResellerEligibility $eligibility) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $this->eligibility->isActive($user)) {
            throw new ApiException('RESELLER_NOT_ELIGIBLE', 403, 'referrals.reseller_not_eligible');
        }

        return $next($request);
    }
}
