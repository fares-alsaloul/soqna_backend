<?php

namespace Tests\Feature\Auth;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Modules\Audit\Models\AuditLog;

/** P08 acceptance: passwords and OTP codes never reach the logs or the audit trail. */
class NoSecretsInLogsTest extends AuthTestCase
{
    public function test_auth_flows_do_not_log_passwords_or_codes(): void
    {
        /** @var list<string> $logged */
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        $phone = '+967771234567';
        $this->postJson('/api/v1/auth/register/request-otp', ['phone' => $phone])->assertOk();
        $code = (string) $this->otp->lastCodeFor($phone);
        $this->postJson('/api/v1/auth/register', ['name' => 'Amal', 'phone' => $phone, 'password' => 'Plain-Secret-91', 'otp' => '000000']);
        $this->postJson('/api/v1/auth/register', ['name' => 'Amal', 'phone' => $phone, 'password' => 'Plain-Secret-91', 'otp' => $code])->assertOk();
        $this->postJson('/api/v1/auth/login', ['phone' => $phone, 'password' => 'Wrong-Secret-77'])->assertStatus(401);

        $this->customer(['phone' => '+967772222222', 'password' => Hash::make('x')]);
        $this->postJson('/api/v1/auth/login', ['phone' => '+967772222222', 'password' => 'Another-Secret-55'])->assertStatus(401);

        $haystack = implode("\n", $logged).' '.AuditLog::query()->get()->toJson();

        foreach (['Plain-Secret-91', 'Wrong-Secret-77', 'Another-Secret-55', $code] as $secret) {
            $this->assertStringNotContainsString($secret, $haystack);
        }
        // Phones are masked in log messages.
        $this->assertStringNotContainsString('771234567', implode("\n", $logged));
    }
}
