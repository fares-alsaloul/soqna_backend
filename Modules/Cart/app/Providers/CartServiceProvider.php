<?php

namespace Modules\Cart\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Cart\Console\PruneGuestCarts;
use Nwidart\Modules\Support\ModuleServiceProvider;

class CartServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Cart';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'cart';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        PruneGuestCarts::class,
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
     * Define module schedules.
     */
    protected function configureSchedules(Schedule $schedule): void
    {
        // D-166: guest carts not changed for the retention period.
        $schedule->command('carts:prune-guests')->dailyAt('03:30')->withoutOverlapping()->onOneServer();
    }
}
