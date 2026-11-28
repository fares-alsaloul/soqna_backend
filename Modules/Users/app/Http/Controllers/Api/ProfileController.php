<?php

namespace Modules\Users\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Auth\Services\AuthService;
use Modules\Users\Http\Requests\ChangePasswordRequest;
use Modules\Users\Http\Requests\UpdateProfileRequest;
use Modules\Users\Http\Resources\MeResource;

/** GET /me, PATCH /me, POST /me/password. */
class ProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success(new MeResource($this->user($request)->load('resellerProfile')));
    }

    public function update(UpdateProfileRequest $request, AuditLogger $audit): JsonResponse
    {
        $user = $this->user($request);
        $before = $user->only(['name', 'email', 'preferred_locale', 'preferred_currency']);

        $user->fill($request->validated())->save();
        $audit->record('profile.updated', $user, before: $before, after: $user->only(array_keys($request->validated())), actor: $user);

        return ApiResponse::success(new MeResource($user->load('resellerProfile')));
    }

    public function changePassword(ChangePasswordRequest $request, AuthService $auth): JsonResponse
    {
        $auth->changePassword($this->user($request), $request->string('password')->toString());

        return ApiResponse::success(message: __('auth.password_changed'));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
