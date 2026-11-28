<?php

namespace Modules\Users\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Users\Http\Requests\DeviceTokenRequest;
use Modules\Users\Models\DeviceToken;

/**
 * Push tokens (registration and removal only; notifications are sent in P18).
 * A token is unique: when a device signs in to another account, the token moves to that account.
 */
class DeviceTokenController extends Controller
{
    public function store(DeviceTokenRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $token = DeviceToken::query()->firstOrNew(['token' => $request->string('token')->toString()]);
        $token->forceFill([
            'user_id' => $user->id,
            'platform' => $request->input('platform'),
            'last_used_at' => now(),
        ])->save();

        return ApiResponse::success(['token' => $token->token, 'platform' => $token->platform->value], status: $token->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request): JsonResponse
    {
        $request->validate(['token' => ['required', 'string', 'max:255']]);

        /** @var User $user */
        $user = $request->user();
        $user->deviceTokens()->where('token', $request->string('token')->toString())->delete();

        return ApiResponse::success();
    }
}
