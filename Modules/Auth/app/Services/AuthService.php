<?php

namespace Modules\Auth\Services;

use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Auth\Enums\OtpCodePurpose;
use Modules\Auth\Models\Role;

/**
 * Customer and reseller sign-up and sign-in with phone and password (D-36, D-62).
 * The same account later gains the reseller role (D-07); a role is never taken from the request.
 */
class AuthService
{
    public function __construct(
        private readonly OtpService $otp,
        private readonly AuditLogger $audit,
    ) {}

    public function requestRegistrationOtp(string $phone): void
    {
        // A guest buyer (D-166) may register with the same phone: the account takes over the guest's orders.
        if (User::query()->where('phone', $phone)->where('is_guest', false)->exists()) {
            throw new ApiException('PHONE_ALREADY_REGISTERED', 409, 'auth.phone_already_registered');
        }

        $this->otp->issue($phone, OtpCodePurpose::Register, app()->getLocale());
    }

    /** @return array{user: User, token: string} */
    public function register(string $name, string $phone, string $password, string $otp, string $deviceName): array
    {
        if (User::query()->where('phone', $phone)->where('is_guest', false)->exists()) {
            throw new ApiException('PHONE_ALREADY_REGISTERED', 409, 'auth.phone_already_registered');
        }

        $this->otp->verify($phone, OtpCodePurpose::Register, $otp);

        $guest = User::query()->where('phone', $phone)->where('is_guest', true)->first();
        if ($guest !== null) {
            return $this->upgradeGuest($guest, $name, $password, $deviceName);
        }

        $user = DB::transaction(function () use ($name, $phone, $password): User {
            $user = new User;
            $user->forceFill([
                'name' => $name,
                'phone' => $phone,
                'password' => $password,
                'phone_verified_at' => now(),
                'preferred_locale' => in_array(app()->getLocale(), ['ar', 'en'], true) ? app()->getLocale() : 'ar',
            ])->save();

            // Every new account is a customer. Admin and reseller roles are never assigned here.
            $user->roles()->attach(Role::query()->where('code', 'customer')->value('id'));

            // Load database defaults (status, currency) into the model.
            return $user->refresh();
        });

        $this->audit->record('auth.registered', $user, actor: $user);

        return ['user' => $user, 'token' => $user->createToken($deviceName)->plainTextToken];
    }

    /**
     * A guest buyer (D-166) becomes a normal account: same row, so the orders placed as a guest are already there.
     *
     * @return array{user: User, token: string}
     */
    public function upgradeGuest(User $guest, string $name, string $password, string $deviceName): array
    {
        if ($guest->status === UserStatus::Suspended) {
            throw new ApiException('ACCOUNT_SUSPENDED', 403, 'auth.account_suspended');
        }

        $guest->forceFill([
            'name' => $name,
            'password' => $password,
            'is_guest' => false,
            'phone_verified_at' => $guest->phone_verified_at ?? now(),
        ])->save();

        $this->audit->record('auth.registered', $guest, actor: $guest, meta: ['from_guest' => true]);

        return ['user' => $guest, 'token' => $guest->createToken($deviceName)->plainTextToken];
    }

    /** @return array{user: User, token: string} */
    public function login(string $phone, string $password, string $deviceName): array
    {
        $user = $this->attempt($phone, $password, 'auth.login');

        return ['user' => $user, 'token' => $user->createToken($deviceName)->plainTextToken];
    }

    /**
     * Shared by the app and the admin panel: lockout per phone, generic error, suspended check after a correct password.
     */
    public function attempt(string $phone, string $password, string $auditPrefix): User
    {
        $key = $this->lockoutKey($phone);
        $maxAttempts = (int) config('souqna.login.max_attempts');

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($key);

            throw new ApiException('TOO_MANY_REQUESTS', 429, 'auth.login_locked', ['minutes' => (int) ceil($seconds / 60)], retryAfter: $seconds);
        }

        /** @var User|null $user */
        $user = User::query()->where('phone', $phone)->first();

        if ($user === null || ! Hash::check($password, $user->password)) {
            RateLimiter::hit($key, (int) config('souqna.login.lockout_minutes') * 60);
            $this->audit->record("{$auditPrefix}.failed", $user, meta: ['phone' => PhoneNumber::mask($phone)]);
            Log::channel('security')->notice('Sign-in failed', ['phone' => PhoneNumber::mask($phone), 'context' => $auditPrefix]);

            throw new ApiException('INVALID_CREDENTIALS', 401, 'auth.invalid_credentials');
        }

        if ($user->status === UserStatus::Suspended) {
            $this->audit->record("{$auditPrefix}.suspended", $user, actor: $user);

            throw new ApiException('ACCOUNT_SUSPENDED', 403, 'auth.account_suspended');
        }

        RateLimiter::clear($key);
        $user->forceFill(['last_login_at' => now()])->save();
        $this->audit->record("{$auditPrefix}.succeeded", $user, actor: $user);

        return $user;
    }

    public function logout(User $user, bool $allDevices): void
    {
        if ($allDevices) {
            $user->tokens()->delete();
        } else {
            $user->currentAccessToken()->delete();
        }

        $this->audit->record($allDevices ? 'auth.logout.all_devices' : 'auth.logout', $user, actor: $user);
    }

    /** Same response whether the number is registered or not (no account enumeration). */
    public function requestPasswordResetOtp(string $phone): void
    {
        $user = User::query()->where('phone', $phone)->first();

        if ($user === null || $user->status === UserStatus::Suspended) {
            return;
        }

        $this->otp->issue($phone, OtpCodePurpose::PasswordReset, app()->getLocale());
    }

    public function resetPassword(string $phone, string $otp, string $password): void
    {
        $this->otp->verify($phone, OtpCodePurpose::PasswordReset, $otp);

        /** @var User $user */
        $user = User::query()->where('phone', $phone)->firstOrFail();

        DB::transaction(function () use ($user, $password): void {
            // A guest buyer (D-166) who sets a password this way becomes a normal account.
            $user->forceFill(['password' => $password, 'is_guest' => false])->save();
            // Every session ends after a reset, on all devices.
            $user->tokens()->delete();
        });

        RateLimiter::clear($this->lockoutKey($phone));
        $this->audit->record('auth.password.reset', $user, actor: $user);
    }

    public function changePassword(User $user, string $newPassword): void
    {
        DB::transaction(function () use ($user, $newPassword): void {
            $user->forceFill(['password' => $newPassword])->save();
            // Keep the device in use, sign out the others. (/me routes are token-authenticated: the app only.)
            $user->tokens()->whereKeyNot($user->currentAccessToken()->getKey())->delete();
        });

        $this->audit->record('auth.password.changed', $user, actor: $user);
    }

    private function lockoutKey(string $phone): string
    {
        return 'login-lock:'.hash('sha256', $phone);
    }
}
