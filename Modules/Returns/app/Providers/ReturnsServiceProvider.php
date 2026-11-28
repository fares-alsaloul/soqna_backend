<?php

namespace Modules\Returns\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Returns\Console\CloseReturnWindows;
use Nwidart\Modules\Support\ModuleServiceProvider;

class ReturnsServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Returns';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'returns';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        CloseReturnWindows::class,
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

    /** P15: return windows are closed hourly; never two runs at once. */
    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->command('returns:close-windows')->hourly()->withoutOverlapping()->onOneServer();
    }
}
