<?php

namespace Tests\Feature\Logging;

use App\Logging\RedactSensitiveData;
use App\Logging\RedactSensitiveDataTap;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * P06 acceptance: passwords, tokens and codes never reach the log files (NFR-03, T10).
 */
class SensitiveDataRedactionTest extends TestCase
{
    private string $logPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logPath = storage_path('logs/redaction-test.log');
        File::delete($this->logPath);

        // Same driver and tap as the real channels, pointed at a temporary file.
        config(['logging.channels.redaction_test' => [
            'driver' => 'single',
            'path' => $this->logPath,
            'level' => 'debug',
            'tap' => [RedactSensitiveDataTap::class],
        ]]);
    }

    protected function tearDown(): void
    {
        File::delete($this->logPath);

        parent::tearDown();
    }

    public function test_sensitive_fields_are_masked_in_the_written_log(): void
    {
        Log::channel('redaction_test')->info('login attempt', [
            'phone' => '+967700000000',
            'password' => 'plain-password-123',
            'otp' => '482913',
            'headers' => ['Authorization' => 'Bearer abc.def.ghi'],
            'payload' => ['access_token' => 'tok_live_xyz', 'card_number' => '4111111111111111'],
            'shipping_fee' => '1500',
        ]);

        $log = File::get($this->logPath);

        foreach (['plain-password-123', '482913', 'abc.def.ghi', 'tok_live_xyz', '4111111111111111'] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }
        $this->assertStringContainsString(RedactSensitiveData::MASK, $log);

        // Non-sensitive values stay readable, including keys that only look similar.
        $this->assertStringContainsString('+967700000000', $log);
        $this->assertStringContainsString('"shipping_fee":"1500"', $log);
    }

    public function test_every_souqna_channel_uses_the_redaction_tap(): void
    {
        foreach (['app', 'security', 'payments', 'audit', 'single', 'daily'] as $channel) {
            $this->assertContains(
                RedactSensitiveDataTap::class,
                config("logging.channels.{$channel}.tap", []),
                "Channel [{$channel}] must mask sensitive data.",
            );
        }
    }
}
