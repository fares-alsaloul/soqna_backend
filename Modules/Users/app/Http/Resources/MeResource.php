<?php

namespace Modules\Users\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Resellers\Enums\ResellerProfileStatus;

/**
 * Contract schema "Me" (docs/api/openapi-v1.yaml). The public_id is exposed as "id"; the internal id never is.
 *
 * @mixin User
 */
class MeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource;

        return [
            'id' => $user->public_id,
            'name' => $user->name,
            'phone' => $user->phone,
            'email' => $user->email,
            'preferred_locale' => $user->preferred_locale,
            'preferred_currency' => $user->preferred_currency,
            // Approved and not suspended (BR-014).
            'is_reseller' => $user->resellerProfile?->status === ResellerProfileStatus::Active,
        ];
    }
}
