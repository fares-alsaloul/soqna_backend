<?php

namespace Modules\Resellers\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Resellers\Http\Resources\ProfileResource;
use Modules\Resellers\Services\ResellerEligibility;

/** GET /reseller/profile: the active marketer's own profile (route middleware reseller.active). */
class ProfileController extends Controller
{
    public function __construct(private readonly ResellerEligibility $eligibility) {}

    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        // The middleware guarantees an active profile.
        $profile = $this->eligibility->activeProfile($user);

        return ApiResponse::success(new ProfileResource($profile?->load('user')));
    }
}
