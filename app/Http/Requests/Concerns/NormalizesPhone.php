<?php

namespace App\Http\Requests\Concerns;

use App\Support\PhoneNumber;

/**
 * Normalises the "phone" input to E.164 before validation, so 77xxxxxxx, 0077…, ٧٧… and +967…
 * all become the same stored value.
 */
trait NormalizesPhone
{
    /** E.164: "+" then 8 to 15 digits. */
    protected const PHONE_RULE = 'regex:/^\+[1-9]\d{7,14}$/';

    protected function prepareForValidation(): void
    {
        if ($this->has('phone') && is_string($this->input('phone'))) {
            $this->merge(['phone' => PhoneNumber::normalize($this->input('phone'))]);
        }
    }
}
