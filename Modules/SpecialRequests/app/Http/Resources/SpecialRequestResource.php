<?php

namespace Modules\SpecialRequests\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\SpecialRequests\Enums\SpecialRequestStatus;
use Modules\SpecialRequests\Models\SpecialRequest;
use Modules\SpecialRequests\Models\SpecialRequestOffer;
use Modules\SpecialRequests\Models\SpecialRequestStatusHistory;

/**
 * The customer's view of their own special request (FR-115). No staff names or ids (assignment is internal).
 * The offer price is informational; buying is a normal order at the catalog price (BR-203, D-142).
 *
 * @mixin SpecialRequest
 */
class SpecialRequestResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var SpecialRequestOffer|null $offer */
        $offer = $this->specialRequestOffers->sortByDesc('id')->first();
        /** @var SpecialRequestStatusHistory|null $unavailable */
        $unavailable = $this->status === SpecialRequestStatus::Unavailable
            ? $this->specialRequestStatusHistories->where('to_status', SpecialRequestStatus::Unavailable->value)->sortByDesc('id')->first()
            : null;

        return [
            'id' => $this->public_id,
            'status' => $this->status->value,
            'description' => $this->description === '' ? null : $this->description,
            'images_count' => $this->specialRequestImages->count(),
            'offer' => $offer === null ? null : [
                'price' => (string) $offer->price,
                'currency' => $offer->currency,
                'availability_days' => (int) $offer->availability_days,
                'response_deadline_at' => $offer->response_deadline_at->toIso8601String(),
                'status' => $offer->status->value,
                'responded_at' => $offer->responded_at?->toIso8601String(),
            ],
            'unavailable_note' => $unavailable?->note,
            'product' => $this->product === null ? null : ['id' => $this->product->public_id, 'slug' => $this->product->slug],
            'history' => $this->specialRequestStatusHistories->sortBy('id')->values()->map(fn (SpecialRequestStatusHistory $h): array => [
                'status' => $h->to_status,
                'at' => $h->created_at->toIso8601String(),
            ])->all(),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
