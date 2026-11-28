<?php

namespace Modules\Audit\Tests\Unit;

use Illuminate\Support\Facades\Log;
use Modules\Audit\Services\LogAuditLogger;
use Tests\TestCase;

/** The P06 file-only implementation, kept as a fallback; the bound implementation is DatabaseAuditLogger. */
class LogAuditLoggerTest extends TestCase
{
    public function test_it_writes_to_the_audit_channel_with_masked_values_and_hashed_ip(): void
    {
        Log::shouldReceive('channel')->once()->with('audit')->andReturnSelf();
        Log::shouldReceive('info')->once()->withArgs(function (string $message, array $context): bool {
            return $message === 'payouts.account.changed'
                && $context['before']['account_number'] === '[REDACTED]'
                && $context['after']['account_number'] === '[REDACTED]'
                && $context['after']['holder'] === 'Ali'
                && is_string($context['ip_hash'])
                && $context['ip_hash'] !== '127.0.0.1';
        });

        app(LogAuditLogger::class)->record(
            action: 'payouts.account.changed',
            before: ['account_number' => '123456789', 'holder' => 'Ali'],
            after: ['account_number' => '987654321', 'holder' => 'Ali'],
        );
    }
}
