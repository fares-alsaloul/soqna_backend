<?php

namespace Modules\Resellers\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Resellers\Models\ResellerApplication;

/** Admin view of a marketer application. The ID proof is only reachable through the signed-link endpoint. */
class AdminApplicationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ResellerApplication $application */
        $application = $this->resource;

        return [
            'id' => $application->public_id,
            'status' => $application->status->value,
            'user' => $application->relationLoaded('user') && $application->user !== null ? [
                'id' => $application->user->public_id,
                'name' => $application->user->name,
                'phone' => $application->user->phone,
            ] : null,
            'full_name' => $application->full_name,
            'phone' => $application->phone,
            'city' => $application->city,
            'email' => $application->email,
            'marketing_channels' => $application->marketing_channels,
            'additional_info' => $application->additional_info,
            'has_id_proof' => $application->id_proof_file_id !== null,
            'review_note' => $application->review_note,
            'reviewed_by' => $application->reviewed_by,
            'reviewed_at' => $application->reviewed_at?->toIso8601String(),
            'reapply_allowed_at' => $application->reapply_allowed_at?->toIso8601String(),
            'previous_applications' => $this->when(isset($this->additional['history']), fn () => $this->additional['history']),
            'created_at' => $application->created_at->toIso8601String(),
            'updated_at' => $application->updated_at?->toIso8601String(),
        ];
    }
}
