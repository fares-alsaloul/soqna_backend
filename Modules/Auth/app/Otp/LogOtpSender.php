<?php

namespace Modules\Auth\Otp;

use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Log;
use Modules\Auth\Contracts\OtpSender;
use Modules\Auth\Enums\OtpCodePurpose;
use RuntimeException;

/**
 * DEVELOPMENT ONLY — NOT READY FOR PRODUCTION.
 *
 * Writes the code to storage/logs/otp-dev.log so a developer can read it. Nothing is sent to the phone.
 * Refuses to run in production, so a missing real provider fails loudly instead of silently.
 */
class LogOtpSender implements OtpSender
{
    public function send(string $phone, string $code, OtpCodePurpose $purpose, string $locale): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The "log" OTP driver is for development only. Configure a real OTP provider.');
        }

        // The code is in the message on purpose (this file is the "inbox" in development).
        // The otp_dev channel is local-only and never shipped.
        Log::channel('otp_dev')->info(sprintf(
            '[%s] OTP for %s: %s',
            $purpose->value,
            PhoneNumber::mask($phone),
            $code,
        ));
    }
}
