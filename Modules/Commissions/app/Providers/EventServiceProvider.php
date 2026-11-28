<?php

namespace Modules\Commissions\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Modules\Commissions\Listeners\ApproveCommissionsOnDelivery;
use Modules\Commissions\Listeners\CancelCommissionsOnCancellation;
use Modules\Commissions\Listeners\CreateCommissionsOnPayment;
use Modules\Commissions\Listeners\HoldCommissionsOnRefund;
use Modules\Commissions\Listeners\MakeCommissionsAvailable;
use Modules\Commissions\Listeners\ReverseCommissionOnReturn;
use Modules\Orders\Events\OrderCancelled;
use Modules\Orders\Events\OrderDelivered;
use Modules\Payments\Events\OrderPaid;
use Modules\Payments\Events\RefundCompleted;
use Modules\Returns\Events\OrderItemReturned;
use Modules\Returns\Events\ReturnWindowClosed;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event handler mappings for the application.
     *
     * @var array<string, array<int, string>>
     */
    protected $listen = [
        OrderPaid::class => [CreateCommissionsOnPayment::class],
        OrderDelivered::class => [ApproveCommissionsOnDelivery::class],
        OrderCancelled::class => [CancelCommissionsOnCancellation::class],
        OrderItemReturned::class => [ReverseCommissionOnReturn::class],
        ReturnWindowClosed::class => [MakeCommissionsAvailable::class],
        RefundCompleted::class => [HoldCommissionsOnRefund::class],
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
