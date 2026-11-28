<?php

namespace Modules\Resellers\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Resellers\Models\ResellerProfile;

/** Admin view of a marketer. Marketing performance arrives with P12 and P20. */
class AdminResellerResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ResellerProfile $profile */
        $profile = $this->resource;
        $user = $profile->user;

        return [
            'id' => $user?->public_id,
            'name' => $user?->name,
            'phone' => $user?->phone,
            'email' => $user?->email,
            'city' => $profile->application?->city,
            'marketing_channels' => $profile->application?->marketing_channels,
            'application_id' => $profile->application?->public_id,
            'status' => $profile->status->value,
            'approved_at' => $profile->approved_at->toIso8601String(),
            'suspended_at' => $profile->suspended_at?->toIso8601String(),
            'suspended_by' => $profile->suspended_by,
            'suspension_reason' => $profile->suspension_reason,
        ];
    }
}
