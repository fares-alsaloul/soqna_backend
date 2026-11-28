<?php

namespace Modules\Auth\Http\Requests;

use App\Http\Requests\Concerns\NormalizesPhone;
use Illuminate\Foundation\Http\FormRequest;

/** POST /auth/register/request-otp and /auth/password/request-otp. */
class PhoneOtpRequest extends FormRequest
{
    use NormalizesPhone;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', self::PHONE_RULE],
        ];
    }
}
