<?php

namespace Modules\Catalog\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Catalog\Models\ProductPrice;

/** One row of a product's price history (append-only). */
class AdminProductPriceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ProductPrice $price */
        $price = $this->resource;

        return [
            'id' => $price->id,
            'currency' => $price->currency,
            'amount' => $price->amount,
            'starts_at' => $price->starts_at->toIso8601String(),
            'created_by' => $price->created_by,
            'created_at' => $price->created_at->toIso8601String(),
        ];
    }
}
