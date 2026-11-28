<?php

namespace Modules\Referrals\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Settings\Services\StoreSettings;
use Nwidart\Modules\Support\ModuleServiceProvider;

class ReferralsServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Referrals';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'referrals';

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

        // Public referral endpoints, per IP. Visits use referrals.click_rate_limit_per_minute (approved 2026-11-22).
        RateLimiter::for('referral-visitors', fn (Request $r) => Limit::perMinute(30)->by('rv:'.$r->ip()));
        RateLimiter::for('referral-visits', fn (Request $r) => Limit::perMinute(app(StoreSettings::class)->int('referrals.click_rate_limit_per_minute') ?? 60)->by('rc:'.$r->ip()));
        RateLimiter::for('referral-install', fn (Request $r) => Limit::perMinute(10)->by('ri:'.$r->ip()));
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
