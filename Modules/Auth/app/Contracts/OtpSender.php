<?php

namespace Modules\Auth\Contracts;

use Modules\Auth\Enums\OtpCodePurpose;

/**
 * Delivers an OTP to a phone (FR-004: the provider is swappable).
 *
 * P08 ships only the development "log" driver. A real SMS (and later WhatsApp, if D-36 changes)
 * provider is added when the owner selects one (P05); no provider is contacted before that.
 */
interface OtpSender
{
    public function send(string $phone, string $code, OtpCodePurpose $purpose, string $locale): void;
}
