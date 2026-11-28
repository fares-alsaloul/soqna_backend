<?php

namespace Modules\Users\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Users\Enums\DeviceTokenPlatform;

/** POST /me/device-tokens (push notifications are sent from P18). */
class DeviceTokenRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:255'],
            'platform' => ['required', Rule::enum(DeviceTokenPlatform::class)],
        ];
    }
}
