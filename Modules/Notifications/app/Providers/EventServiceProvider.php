<?php

namespace Modules\Notifications\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Modules\Notifications\Listeners\CustomerNotifications;
use Modules\Notifications\Listeners\MarketerAndStaffNotifications;
use Modules\Notifications\Listeners\StaffOperationsNotifications;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event handler mappings for the application.
     *
     * @var array<string, array<int, string>>
     */
    protected $listen = [];

    /** @var array<int, class-string> P18: who is told what. */
    protected $subscribe = [
        CustomerNotifications::class,
        MarketerAndStaffNotifications::class,
        StaffOperationsNotifications::class,
    ];

    /**
     * Indicates if events should be discovered.
     *
     * @var bool
     */
    protected static $shouldDiscoverEvents = true;

    /**
     * Configure the proper event listeners for email verification.
     */
    protected function configureEmailVerification(): void {}
}
