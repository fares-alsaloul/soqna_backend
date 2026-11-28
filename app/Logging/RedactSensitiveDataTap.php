<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Logger as MonologLogger;

/**
 * Laravel logging "tap" (config/logging.php): adds the RedactSensitiveData
 * processor to a channel, so every record is masked before any handler writes it.
 */
class RedactSensitiveDataTap
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if ($monolog instanceof MonologLogger) {
            $monolog->pushProcessor(new RedactSensitiveData);
        }
    }
}
