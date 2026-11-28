<?php

namespace Modules\SpecialRequests\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\SpecialRequests\Models\SpecialRequest;
use Modules\SpecialRequests\Models\SpecialRequestImage;
use Modules\SpecialRequests\Models\SpecialRequestOffer;
use Modules\SpecialRequests\Models\SpecialRequestStatusHistory;

/**
 * The team's view (permission special_requests.manage only, BR-197). Images are listed by id: each opens through a
 * short-lived signed link that is audited. No marketer or attribution fields exist (BR-205).
 *
 * @mixin SpecialRequest
 */
class AdminSpecialRequestResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'status' => $this->status->value,
            'description' => $this->description === '' ? null : $this->description,
            'customer' => [
                'id' => $this->user->public_id,
                'name' => $this->user->name,
                'phone' => $this->user->phone,
                'preferred_currency' => $this->user->preferred_currency,
            ],
            'assigned_to' => $this->assignedTo === null ? null : ['id' => $this->assignedTo->id, 'name' => $this->assignedTo->name],
            'images' => $this->specialRequestImages->sortBy('id')->values()->map(fn (SpecialRequestImage $i): array => [
                'id' => $i->id,
                'mime_type' => $i->file->mime_type,
                'size_bytes' => (int) $i->file->size_bytes,
            ])->all(),
            'offers' => $this->specialRequestOffers->sortBy('id')->values()->map(fn (SpecialRequestOffer $o): array => [
                'id' => $o->id,
                'price' => (string) $o->price,
                'currency' => $o->currency,
                'availability_days' => (int) $o->availability_days,
                'response_deadline_at' => $o->response_deadline_at->toIso8601String(),
                'status' => $o->status->value,
                'created_by' => (int) $o->created_by,
                'responded_at' => $o->responded_at?->toIso8601String(),
                'created_at' => $o->created_at->toIso8601String(),
            ])->all(),
            'product' => $this->product === null ? null : ['id' => $this->product->public_id, 'slug' => $this->product->slug],
            'history' => $this->specialRequestStatusHistories->sortBy('id')->values()->map(fn (SpecialRequestStatusHistory $h): array => [
                'from' => $h->from_status,
                'to' => $h->to_status,
                'actor_id' => $h->actor_id === null ? null : (int) $h->actor_id,
                'note' => $h->note,
                'at' => $h->created_at->toIso8601String(),
            ])->all(),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
