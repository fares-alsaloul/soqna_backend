<?php

namespace Modules\Auth\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Auth\Events\UserRegistered;
use Modules\Auth\Http\Requests\LoginRequest;
use Modules\Auth\Http\Requests\PasswordResetRequest;
use Modules\Auth\Http\Requests\PhoneOtpRequest;
use Modules\Auth\Http\Requests\RegisterRequest;
use Modules\Auth\Services\AuthService;
use Modules\Users\Http\Resources\MeResource;

/** Mobile app authentication with Sanctum personal access tokens (D-62). */
class AuthController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    public function requestRegistrationOtp(PhoneOtpRequest $request): JsonResponse
    {
        $this->auth->requestRegistrationOtp($request->string('phone')->toString());

        return ApiResponse::success(message: __('auth.otp_sent'));
    }

    public function register(RegisterRequest $request): JsonResponse
    {
        $result = $this->auth->register(
            name: $request->string('name')->trim()->toString(),
            phone: $request->string('phone')->toString(),
            password: $request->string('password')->toString(),
            otp: $request->string('otp')->toString(),
            deviceName: $this->deviceName($request),
        );

        // P12: the Referrals module links the visitor's earlier referral clicks to the new account.
        $visitorToken = $request->input('visitor_token');
        UserRegistered::dispatch($result['user'], is_string($visitorToken) && $visitorToken !== '' ? $visitorToken : null);

        return ApiResponse::success($this->tokenPayload($result['user'], $result['token']), __('auth.registered'));
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->auth->login(
            $request->string('phone')->toString(),
            $request->string('password')->toString(),
            $this->deviceName($request),
        );

        return ApiResponse::success($this->tokenPayload($result['user'], $result['token']), __('auth.logged_in'));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->validate(['all_devices' => ['sometimes', 'boolean']]);

        /** @var User $user */
        $user = $request->user();
        $this->auth->logout($user, $request->boolean('all_devices'));

        return ApiResponse::success(message: __('auth.logged_out'));
    }

    public function requestPasswordResetOtp(PhoneOtpRequest $request): JsonResponse
    {
        $this->auth->requestPasswordResetOtp($request->string('phone')->toString());

        return ApiResponse::success(message: __('auth.reset_otp_sent'));
    }

    public function resetPassword(PasswordResetRequest $request): JsonResponse
    {
        $this->auth->resetPassword(
            $request->string('phone')->toString(),
            $request->string('otp')->toString(),
            $request->string('password')->toString(),
        );

        return ApiResponse::success(message: __('auth.password_reset'));
    }

    /** @return array{token: string, user: array<string, mixed>} */
    private function tokenPayload(User $user, string $token): array
    {
        return ['token' => $token, 'user' => (new MeResource($user->load('resellerProfile')))->resolve()];
    }

    private function deviceName(Request $request): string
    {
        $name = trim((string) $request->input('device_name', ''));

        return $name === '' ? 'mobile' : mb_substr($name, 0, 100);
    }
}
