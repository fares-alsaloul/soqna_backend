<?php

namespace Modules\Resellers\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Resellers\Models\ResellerProfile;

/**
 * The marketer's own profile. Only P02 fields: identity comes from the account.
 * No store name, store logo or store link exists (marketing by commission only, D-A).
 */
class ProfileResource extends JsonResource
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
            'status' => $profile->status->value,
            'approved_at' => $profile->approved_at->toIso8601String(),
        ];
    }
}
