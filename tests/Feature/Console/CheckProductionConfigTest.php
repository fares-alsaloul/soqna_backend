<?php

namespace Tests\Feature\Console;

use App\Console\Commands\CheckProductionConfig;
use Tests\TestCase;

/** S-04: the production configuration check. It reads config only and prints no secret. */
class CheckProductionConfigTest extends TestCase
{
    private function safe(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'app.url' => 'https://api.example.test',
            'session.secure' => true,
            'session.encrypt' => true,
            'cors.allowed_origins' => ['https://admin.example.test'],
            'sanctum.stateful' => ['admin.example.test'],
            'logging.channels.app.level' => 'warning',
            'souqna.otp.driver' => 'sms',
            'souqna.otp.fixed_code' => '',
            'souqna.admin_seed.phone' => '',
            'souqna.admin_seed.password' => '',
            'souqna.rate_limits.api_per_minute' => 60,
            'souqna.rate_limits.auth_per_minute' => 10,
            'souqna.auth.token_idle_days' => 60,
            'souqna.referrals.share_base_url' => 'https://example.test',
        ]);
    }

    /** @return list<string> */
    private function errors(): array
    {
        return collect(app(CheckProductionConfig::class)->problems())
            ->where(0, 'error')->pluck(1)->all();
    }

    public function test_a_safe_production_configuration_has_no_errors(): void
    {
        $this->safe();

        $this->assertSame([], $this->errors());
        $this->artisan('souqna:check-production')->assertExitCode(0);
    }

    public function test_each_unsafe_value_is_an_error(): void
    {
        $cases = [
            'APP_ENV' => ['app.env' => 'local'],
            'APP_DEBUG' => ['app.debug' => true],
            'APP_KEY' => ['app.key' => ''],
            'APP_URL' => ['app.url' => 'http://api.example.test'],
            'SESSION_SECURE_COOKIE' => ['session.secure' => null],
            'SESSION_ENCRYPT' => ['session.encrypt' => false],
            'FRONTEND_URL' => ['cors.allowed_origins' => ['http://localhost:3000']],
            'SANCTUM_STATEFUL_DOMAINS' => ['sanctum.stateful' => ['localhost:3000', 'admin.example.test']],
            'LOG_LEVEL' => ['logging.channels.app.level' => 'debug'],
            'OTP_DRIVER' => ['souqna.otp.driver' => 'log'],
            'OTP_FIXED_CODE' => ['souqna.otp.fixed_code' => '123456'],
            'ADMIN_SEED_PHONE' => ['souqna.admin_seed.password' => 'x'],
            'RATE_LIMIT_API_PER_MINUTE' => ['souqna.rate_limits.api_per_minute' => 600],
            'RATE_LIMIT_AUTH_PER_MINUTE' => ['souqna.rate_limits.auth_per_minute' => 60],
            'REFERRAL_SHARE_BASE_URL' => ['souqna.referrals.share_base_url' => 'http://localhost'],
        ];

        foreach ($cases as $name => $override) {
            $this->safe();
            config($override);
            $errors = $this->errors();
            $this->assertCount(1, $errors, $name.': '.implode(' | ', $errors));
            $this->assertStringContainsString($name, $errors[0]);
        }

        $this->artisan('souqna:check-production')->assertExitCode(1);
    }

    public function test_it_never_prints_secret_values(): void
    {
        $this->safe();
        config(['souqna.admin_seed.password' => 'very-secret-value', 'souqna.otp.fixed_code' => '987654']);

        $this->artisan('souqna:check-production')
            ->doesntExpectOutputToContain('very-secret-value')
            ->doesntExpectOutputToContain('987654')
            ->assertExitCode(1);
    }
}
