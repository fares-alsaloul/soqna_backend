<?php

namespace App\Support\Api;

/**
 * General error codes from docs/api/error-codes.md §1.
 *
 * The code is stable and never translated. Domain codes (auth, payments, …)
 * are added by their modules when those phases start.
 */
enum ErrorCode: string
{
    case ValidationFailed = 'VALIDATION_FAILED';
    case Unauthenticated = 'UNAUTHENTICATED';
    case Forbidden = 'FORBIDDEN';
    case NotFound = 'NOT_FOUND';
    case TooManyRequests = 'TOO_MANY_REQUESTS';
    case DuplicateRequest = 'DUPLICATE_REQUEST';
    case ConflictState = 'CONFLICT_STATE';
    case ServerError = 'SERVER_ERROR';

    public function status(): int
    {
        return match ($this) {
            self::ValidationFailed => 422,
            self::Unauthenticated => 401,
            self::Forbidden => 403,
            self::NotFound => 404,
            self::TooManyRequests => 429,
            self::DuplicateRequest, self::ConflictState => 409,
            self::ServerError => 500,
        };
    }

    public function translationKey(): string
    {
        return 'errors.'.strtolower($this->value);
    }
}
