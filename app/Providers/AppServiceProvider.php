<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
    }

    /**
     * Default limits (P06). Values are starting points in config/souqna.php;
     * OTP-specific limits belong to P08 and are not approved yet.
     */
    private function configureRateLimiting(): void
    {
        // Every /api route: per user when signed in, otherwise per IP.
        // Admin panel routes have their own, higher budget (S-07), counted apart from the app's.
        RateLimiter::for('api', function (Request $request) {
            $key = $request->user()?->getAuthIdentifier() ?? $request->ip();

            if ($request->is('api/v1/admin', 'api/v1/admin/*')) {
                return Limit::perMinute((int) config('souqna.rate_limits.admin_per_minute'))->by('admin:'.$key);
            }

            return Limit::perMinute((int) config('souqna.rate_limits.api_per_minute'))->by($key);
        });

        // Sign-in and other auth endpoints (use with ->middleware('throttle:auth')).
        // Keyed by IP and by phone, so one IP cannot try many phones and one phone cannot be tried from many IPs.
        RateLimiter::for('auth', function (Request $request) {
            $perMinute = (int) config('souqna.rate_limits.auth_per_minute');
            $phone = (string) $request->input('phone', '');

            return [
                Limit::perMinute($perMinute)->by('auth-ip:'.$request->ip()),
                Limit::perMinute($perMinute)->by('auth-phone:'.sha1($phone)),
            ];
        });
    }
}
