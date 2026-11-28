<?php

namespace Modules\Reels\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Reels\Contracts\ReelVideoProcessor;
use Modules\Reels\Services\PassThroughReelVideoProcessor;
use Nwidart\Modules\Support\ModuleServiceProvider;

class ReelsServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Reels';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'reels';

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
     * Define module schedules.
     *
     * @param  $schedule
     */
    // protected function configureSchedules(Schedule $schedule): void
    // {
    //     $schedule->command('inspire')->hourly();
    // }

    public function register(): void
    {
        parent::register();

        // D-144: keeps the MP4 as uploaded until a video provider is chosen (not production-ready).
        $this->app->bind(ReelVideoProcessor::class, PassThroughReelVideoProcessor::class);
    }
}
