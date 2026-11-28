<?php

namespace Modules\Auth\Http\Requests\Admin;

use App\Http\Requests\Concerns\NormalizesPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Modules\Auth\Services\PermissionService;

/** POST /admin/staff. Staff sign in with phone and password (D-62); no OTP for staff accounts. */
class StaffRequest extends FormRequest
{
    use NormalizesPhone;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'phone' => ['required', 'string', self::PHONE_RULE, Rule::unique('users', 'phone')],
            'email' => ['nullable', 'email', 'max:190', Rule::unique('users', 'email')],
            'password' => ['required', 'string', Password::min(10)->letters()->numbers(), 'max:72'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', 'distinct', Rule::exists('roles', 'code')->whereNotIn('code', PermissionService::NON_STAFF_ROLES)],
        ];
    }
}
