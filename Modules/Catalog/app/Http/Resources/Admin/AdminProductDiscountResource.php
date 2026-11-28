<?php

namespace Modules\Catalog\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Catalog\Models\ProductDiscount;

/** A product discount for the admin panel (D-165). state: scheduled, current or ended. */
class AdminProductDiscountResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ProductDiscount $d */
        $d = $this->resource;
        $now = now();
        $ends = $d->endsAt();
        $state = $ends !== null && ! $ends->greaterThan($now)
            ? 'ended'
            : ($d->starts_at->greaterThan($now) ? 'scheduled' : 'current');

        return [
            'id' => $d->id,
            'sale_amount_yer' => bcadd((string) $d->sale_amount_yer, '0', 0),
            'starts_at' => $d->starts_at->toIso8601String(),
            'ends_at' => $d->ends_at?->toIso8601String(),
            'stopped_at' => $d->stopped_at?->toIso8601String(),
            'state' => $state,
            'created_by_name' => $d->createdBy?->name,
            'created_at' => $d->created_at->toIso8601String(),
        ];
    }
}
