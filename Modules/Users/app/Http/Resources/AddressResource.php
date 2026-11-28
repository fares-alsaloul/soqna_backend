<?php

namespace Modules\Users\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Users\Models\Address;

/**
 * Contract schema "Address". addresses has no public_id in P02, so "id" is the internal id;
 * every lookup is scoped to the signed-in user (another user's id returns 404).
 *
 * @mixin Address
 */
class AddressResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Address $address */
        $address = $this->resource;

        return [
            'id' => $address->id,
            'label' => $address->label,
            'recipient_name' => $address->recipient_name,
            'phone' => $address->phone,
            'delivery_zone' => $address->deliveryZone === null ? null : [
                'id' => $address->deliveryZone->id,
                'city' => $address->deliveryZone->city,
                'area' => $address->deliveryZone->area,
            ],
            'address_line' => $address->address_line,
            'landmark' => $address->landmark,
            'latitude' => $address->latitude,
            'longitude' => $address->longitude,
            'is_default' => $address->is_default,
            'is_active' => $address->is_active,
        ];
    }
}
