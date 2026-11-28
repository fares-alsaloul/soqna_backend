<?php

namespace Modules\Commissions\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Commissions\Console\MakeCommissionsAvailable;
use Modules\Commissions\Console\RepairMissingCommissions;
use Nwidart\Modules\Support\ModuleServiceProvider;

class CommissionsServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Commissions';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'commissions';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        MakeCommissionsAvailable::class,
        RepairMissingCommissions::class,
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

    /**
     * D-14: the hourly safety net after ReturnWindowClosed (a dispute closed or a hold lifted later).
     * F-01 (P26): commissions missing after a failure right after payment; runs first so they follow the same day.
     */
    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->command('commissions:repair-missing')->hourly()->withoutOverlapping()->onOneServer();
        $schedule->command('commissions:make-available')->hourly()->withoutOverlapping()->onOneServer();
    }
}
