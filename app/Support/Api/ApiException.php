<?php

namespace App\Support\Api;

use RuntimeException;

/**
 * A business error that maps to a stable code in docs/api/error-codes.md.
 *
 * Modules throw it (or a subclass) with their own code and translation key;
 * the exception handler renders it in the unified error envelope.
 */
class ApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $replace  translation placeholders
     * @param  array<string, list<string>>  $errors  optional field errors
     * @param  int|null  $retryAfter  seconds, sent as the Retry-After header (429 responses)
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        public readonly string $translationKey,
        public readonly array $replace = [],
        public readonly array $errors = [],
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($errorCode);
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    public static function fromCode(ErrorCode $code, array $replace = []): self
    {
        return new self($code->value, $code->status(), $code->translationKey(), $replace);
    }
}
