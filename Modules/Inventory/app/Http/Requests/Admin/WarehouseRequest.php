<?php

namespace Modules\Inventory\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Inventory\Models\Warehouse;

/** POST /admin/warehouses and PATCH /admin/warehouses/{warehouseId}. Lower priority = chosen first. */
class WarehouseRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $warehouse = $this->route('warehouse');

        return [
            'code' => [$creating ? 'required' : 'sometimes', 'string', 'max:32', 'regex:/^[A-Z0-9_-]+$/',
                Rule::unique('warehouses', 'code')->ignore($warehouse instanceof Warehouse ? $warehouse->id : null)],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:150'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'priority' => ['sometimes', 'integer', 'between:0,32767'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
