<?php

namespace Modules\Orders\Http\Requests;

use App\Http\Requests\Concerns\NormalizesPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Modules\Orders\Enums\OrderPaymentMethod;

/**
 * POST /guest/orders (D-166): the buyer's name and phone (with the OTP sent to it), the delivery address,
 * the payment method, and optionally a password to create an account at the same time.
 */
class GuestOrderRequest extends FormRequest
{
    use NormalizesPhone;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $length = (int) config('souqna.otp.length');

        return [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'phone' => ['required', 'string', self::PHONE_RULE],
            'otp' => ['required', 'string', "digits:{$length}"],
            'delivery_zone_id' => ['required', 'integer', Rule::exists('delivery_zones', 'id')->where('is_active', true)],
            'address_line' => ['required', 'string', 'max:255'],
            'landmark' => ['sometimes', 'nullable', 'string', 'max:255'],
            'payment_method' => ['required', Rule::enum(OrderPaymentMethod::class)],
            'currency' => ['required', 'string', 'size:3'],
            'expected_grand_total' => ['sometimes', 'nullable', 'array:amount,currency'],
            'expected_grand_total.amount' => ['required_with:expected_grand_total', 'string', 'max:20'],
            'create_account' => ['required', 'boolean'],
            'password' => ['exclude_unless:create_account,true', 'required', 'string', Password::min(8), 'max:72'],
            'visitor_token' => ['sometimes', 'nullable', 'string', 'max:64'],
            'device_name' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }
}
