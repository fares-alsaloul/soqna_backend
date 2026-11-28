<?php

namespace Modules\Auth\Http\Requests;

use App\Http\Requests\Concerns\NormalizesPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/** POST /auth/password/reset. */
class PasswordResetRequest extends FormRequest
{
    use NormalizesPhone;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $length = (int) config('souqna.otp.length');

        return [
            'phone' => ['required', 'string', self::PHONE_RULE],
            'otp' => ['required', 'string', "digits:{$length}"],
            'password' => ['required', 'string', Password::min(8), 'max:72'],
        ];
    }
}
