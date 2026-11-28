<?php

namespace Modules\Notifications\Providers;

use Illuminate\Support\Facades\Log;
use Modules\Notifications\Push\FakePushSender;
use Modules\Notifications\Push\FcmHttpV1Sender;
use Modules\Notifications\Push\PushSender;
use Nwidart\Modules\Support\ModuleServiceProvider;

class NotificationsServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Notifications';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'notifications';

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

    /** The push sender from config('souqna.push.driver'): fake (default, no network) or fcm (D-127). */
    public function register(): void
    {
        parent::register();

        $this->app->singleton(PushSender::class, function (): PushSender {
            if (config('souqna.push.driver') === 'fcm') {
                return new FcmHttpV1Sender((string) config('souqna.push.fcm_credentials_path'));
            }
            if ($this->app->isProduction()) {
                Log::channel('push')->warning('PUSH_DRIVER is not fcm in production: pushes are not sent.');
            }

            return new FakePushSender;
        });
    }
}
