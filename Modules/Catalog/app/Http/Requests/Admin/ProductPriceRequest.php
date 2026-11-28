<?php

namespace Modules\Catalog\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /admin/products/{productId}/prices — adds a price (now or scheduled).
 * The amount is a decimal string; precision per currency is checked by PricingService (BR-123).
 */
class ProductPriceRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'currency' => ['required', 'string', 'size:3'],
            'amount' => ['required', 'string', 'max:20'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
