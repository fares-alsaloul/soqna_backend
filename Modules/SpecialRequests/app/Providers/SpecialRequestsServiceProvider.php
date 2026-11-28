<?php

namespace Modules\SpecialRequests\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\SpecialRequests\Console\ExpireSpecialRequestOffers;
use Nwidart\Modules\Support\ModuleServiceProvider;

class SpecialRequestsServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'SpecialRequests';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'specialrequests';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        ExpireSpecialRequestOffers::class,
    ];

    /**
     * Provider classes to register.
     *
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /** D-139: offers past their response deadline become expired, hourly. */
    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->command('special-requests:expire-offers')->hourly()->withoutOverlapping()->onOneServer();
    }
}
