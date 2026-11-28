<?php

namespace Modules\Audit\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Audit\Services\DatabaseAuditLogger;
use Nwidart\Modules\Support\ModuleServiceProvider;

class AuditServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Audit';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'audit';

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

    /**
     * Public bindings of the module. DatabaseAuditLogger since P08 (LogAuditLogger was the P06 file-only version).
     *
     * @var array<class-string, class-string>
     */
    public array $singletons = [
        AuditLogger::class => DatabaseAuditLogger::class,
    ];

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
