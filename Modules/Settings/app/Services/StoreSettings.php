<?php

namespace Modules\Settings\Services;

use Modules\Settings\Models\StoreSetting;

/**
 * Typed reads of store_settings. Values are JSON; a NULL value means "not decided yet" and returns null,
 * so the feature that needs it can stay off (CLAUDE.md §2). Values are read per call: an admin change
 * applies to the next request.
 */
class StoreSettings
{
    public function raw(string $key): mixed
    {
        $json = StoreSetting::query()->toBase()->where('setting_key', $key)->value('value');

        return is_string($json) ? json_decode($json, true) : null;
    }

    public function int(string $key): ?int
    {
        $value = $this->raw($key);

        return is_numeric($value) ? (int) $value : null;
    }

    public function string(string $key): ?string
    {
        $value = $this->raw($key);

        return is_string($value) ? $value : null;
    }
}
