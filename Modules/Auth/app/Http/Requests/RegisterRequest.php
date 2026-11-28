<?php

namespace Modules\Auth\Http\Requests;

use App\Http\Requests\Concerns\NormalizesPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * POST /auth/register. Only these fields are read; anything else (role, status, is_admin…) is ignored.
 */
class RegisterRequest extends FormRequest
{
    use NormalizesPhone;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $length = (int) config('souqna.otp.length');

        return [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'phone' => ['required', 'string', self::PHONE_RULE],
            'password' => ['required', 'string', Password::min(8), 'max:72'],
            'otp' => ['required', 'string', "digits:{$length}"],
            'device_name' => ['nullable', 'string', 'max:100'],
            // Links referral visits to the new account (BR-049). Accepted now, used from P12.
            'visitor_token' => ['nullable', 'string', 'max:64'],
        ];
    }
}
