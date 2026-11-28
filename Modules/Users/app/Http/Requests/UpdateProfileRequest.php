<?php

namespace Modules\Users\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /me: name, email, preferred language and currency only.
 * The phone, status, roles and password cannot be changed here.
 */
class UpdateProfileRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:2', 'max:150'],
            'email' => ['sometimes', 'nullable', 'email', 'max:190', Rule::unique('users', 'email')->ignore($this->user()?->getKey())],
            'preferred_locale' => ['sometimes', 'string', Rule::exists('languages', 'code')->where('is_active', true)],
            'preferred_currency' => ['sometimes', 'string', Rule::exists('currencies', 'code')->where('is_active', true)],
        ];
    }
}
