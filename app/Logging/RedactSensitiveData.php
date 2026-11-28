<?php

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Monolog processor that masks sensitive fields in log context and extra data
 * (NFR-03, threat T10). Attached to log channels by RedactSensitiveDataTap.
 */
class RedactSensitiveData implements ProcessorInterface
{
    public const MASK = '[REDACTED]';

    /**
     * Key fragments matched case-insensitively against every array key.
     *
     * @var list<string>
     */
    public const SENSITIVE_KEYS = [
        'password',
        'passcode',
        'token',
        'secret',
        'authorization',
        'cookie',
        'api_key',
        'apikey',
        'card',
        'cvv',
        'cvc',
        'otp',
        'code_hash',
        'iban',
        'account_number',
    ];

    /**
     * Short keys matched exactly, because as fragments they would hit unrelated keys
     * ("pin" is inside "shipping").
     *
     * @var list<string>
     */
    public const EXACT_KEYS = ['pin', 'code'];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            context: $this->redact($record->context),
            extra: $this->redact($record->extra),
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitive($key)) {
                $data[$key] = self::MASK;

                continue;
            }

            if (is_array($value)) {
                $data[$key] = $this->redact($value);
            }
        }

        return $data;
    }

    private function isSensitive(string $key): bool
    {
        $key = strtolower($key);

        if (in_array($key, self::EXACT_KEYS, true)) {
            return true;
        }

        foreach (self::SENSITIVE_KEYS as $fragment) {
            if (str_contains($key, $fragment)) {
                return true;
            }
        }

        return false;
    }
}
