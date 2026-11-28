<?php

namespace Modules\Auth\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use InvalidArgumentException;
use Modules\Auth\Contracts\OtpSender;
use Modules\Auth\Http\Middleware\EnsurePermission;
use Modules\Auth\Http\Middleware\EnsureRole;
use Modules\Auth\Http\Middleware\EnsureStaff;
use Modules\Auth\Otp\LogOtpSender;
use Modules\Auth\Services\PermissionService;
use Nwidart\Modules\Support\ModuleServiceProvider;

class AuthServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Auth';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'auth';

    /**
     * Provider classes to register.
     *
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /** @var array<class-string, class-string> */
    public array $singletons = [
        PermissionService::class => PermissionService::class,
    ];

    public function register(): void
    {
        parent::register();

        // OTP sender selected by config('souqna.otp.driver'). Only "log" (development) exists until a provider is chosen (P05).
        $this->app->singleton(OtpSender::class, fn () => match (config('souqna.otp.driver')) {
            'log' => new LogOtpSender,
            default => throw new InvalidArgumentException('Unknown OTP driver ['.config('souqna.otp.driver').'].'),
        });
    }

    public function boot(): void
    {
        parent::boot();

        Route::aliasMiddleware('staff', EnsureStaff::class);
        Route::aliasMiddleware('permission', EnsurePermission::class);
        Route::aliasMiddleware('role', EnsureRole::class);

        // S-03: an app token stops working after N days without use. Each request moves last_used_at,
        // so an active user stays signed in; a stolen token left unused, or a forgotten device, expires.
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $isValid): bool {
            $idleDays = (int) config('souqna.auth.token_idle_days');
            if (! $isValid || $idleDays <= 0) {
                return $isValid;
            }

            return ($token->last_used_at ?? $token->created_at)->gt(now()->subDays($idleDays));
        });

        // Permission codes ("orders.view", …) are granted from the database; other abilities fall through to policies.
        Gate::before(function (User $user, string $ability): ?bool {
            if (! str_contains($ability, '.')) {
                return null;
            }

            return app(PermissionService::class)->has($user, $ability) ? true : null;
        });
    }
}
