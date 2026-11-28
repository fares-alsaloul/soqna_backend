<?php

namespace Tests\Support;

use Modules\Auth\Contracts\OtpSender;
use Modules\Auth\Enums\OtpCodePurpose;

/** Captures OTP codes in memory instead of sending them. */
class FakeOtpSender implements OtpSender
{
    /** @var list<array{phone: string, code: string, purpose: OtpCodePurpose, locale: string}> */
    public array $sent = [];

    public function send(string $phone, string $code, OtpCodePurpose $purpose, string $locale): void
    {
        $this->sent[] = ['phone' => $phone, 'code' => $code, 'purpose' => $purpose, 'locale' => $locale];
    }

    public function lastCodeFor(string $phone): ?string
    {
        foreach (array_reverse($this->sent) as $message) {
            if ($message['phone'] === $phone) {
                return $message['code'];
            }
        }

        return null;
    }
}
