<?php

namespace Modules\Orders\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Nwidart\Modules\Support\ModuleServiceProvider;

class OrdersServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Orders';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'orders';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    // protected array $commands = [];

    /**
     * Provider classes to register.
     *
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    public function boot(): void
    {
        parent::boot();

        // Placing orders: 10 per minute per account (a retry with the same Idempotency-Key is cheap anyway).
        RateLimiter::for('checkout', fn (Request $r) => Limit::perMinute(10)->by('checkout:'.($r->user()?->getAuthIdentifier() ?? $r->ip())));
        // Guests (D-166): per address, since there is no account yet. OTP sending has its own per-phone limits.
        RateLimiter::for('guest-cart', fn (Request $r) => Limit::perMinute(120)->by('guest-cart:'.$r->ip()));
        RateLimiter::for('guest-checkout', fn (Request $r) => Limit::perMinute(10)->by('guest-checkout:'.$r->ip()));
        RateLimiter::for('order-tracking', fn (Request $r) => Limit::perMinute(10)->by('order-tracking:'.$r->ip()));
    }

    /**
     * Define module schedules.
     *
     * @param  $schedule
     */
    // protected function configureSchedules(Schedule $schedule): void
    // {
    //     $schedule->command('inspire')->hourly();
    // }
}
