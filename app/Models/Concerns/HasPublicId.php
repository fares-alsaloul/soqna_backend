<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Support\Str;

/**
 * public_id: the ULID exposed in the API (DD-02); id stays the internal auto-increment key.
 *
 * Generated in uppercase Crockford Base32, matching the contract's PublicId pattern
 * (docs/api/openapi-v1.yaml: ^[0-9A-HJKMNP-TV-Z]{26}$). Laravel's HasUlids alone produces lowercase.
 */
trait HasPublicId
{
    use HasUlids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function newUniqueId(): string
    {
        return (string) Str::ulid();
    }
}
