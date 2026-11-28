<?php

namespace Modules\Users\Http\Requests;

use App\Http\Requests\Concerns\NormalizesPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /me/addresses (all required fields) and PATCH /me/addresses/{id} (any subset, plus is_active). */
class AddressRequest extends FormRequest
{
    use NormalizesPhone;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'label' => ['sometimes', 'nullable', 'string', 'max:50'],
            'recipient_name' => [$required, 'string', 'min:2', 'max:150'],
            'phone' => [$required, 'string', self::PHONE_RULE],
            'delivery_zone_id' => [$required, 'integer', Rule::exists('delivery_zones', 'id')->where('is_active', true)],
            'address_line' => [$required, 'string', 'max:255'],
            'landmark' => ['sometimes', 'nullable', 'string', 'max:255'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'is_default' => ['sometimes', 'boolean'],
            // Deactivate only through PATCH; addresses are never hard-deleted (orders keep snapshots).
            'is_active' => $this->isMethod('post') ? ['prohibited'] : ['sometimes', 'boolean'],
        ];
    }
}
