<?php

namespace Modules\Payments\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Payments\Console\ExpireTransferOrders;
use Nwidart\Modules\Support\ModuleServiceProvider;

class PaymentsServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Payments';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'payments';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        ExpireTransferOrders::class,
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

    /** D-100: the submission window is enforced every five minutes; never two runs at once. */
    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->command('payments:expire-transfers')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
    }
}
