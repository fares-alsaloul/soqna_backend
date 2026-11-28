<?php

namespace Modules\Catalog\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /admin/products — filters for the admin list. */
class ProductIndexRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(['draft', 'active', 'inactive', 'archived'])],
            'category_id' => ['sometimes', 'integer'],
            'q' => ['sometimes', 'string', 'max:100'],
            // D-164: the restock list (not archived, nothing available).
            'stock' => ['sometimes', Rule::in(['out'])],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ];
    }
}
