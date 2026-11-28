<?php

namespace Modules\Inventory\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Inventory\Models\Warehouse;

class WarehouseResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Warehouse $warehouse */
        $warehouse = $this->resource;

        return [
            'id' => $warehouse->id,
            'code' => $warehouse->code,
            'name' => $warehouse->name,
            'city' => $warehouse->city,
            'priority' => $warehouse->priority,
            'is_active' => $warehouse->is_active,
            'created_at' => $warehouse->created_at->toIso8601String(),
            'updated_at' => $warehouse->updated_at?->toIso8601String(),
        ];
    }
}
