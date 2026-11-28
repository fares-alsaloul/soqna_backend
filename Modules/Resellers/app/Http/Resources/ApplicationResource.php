<?php

namespace Modules\Resellers\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Resellers\Models\ResellerApplication;

/** The applicant's own view of an application: no reviewer identity, no file path. */
class ApplicationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ResellerApplication $application */
        $application = $this->resource;

        return [
            'id' => $application->public_id,
            'status' => $application->status->value,
            'full_name' => $application->full_name,
            'phone' => $application->phone,
            'city' => $application->city,
            'email' => $application->email,
            'marketing_channels' => $application->marketing_channels,
            'additional_info' => $application->additional_info,
            'has_id_proof' => $application->id_proof_file_id !== null,
            'review_note' => $application->review_note,
            'reviewed_at' => $application->reviewed_at?->toIso8601String(),
            'reapply_allowed_at' => $application->reapply_allowed_at?->toIso8601String(),
            'created_at' => $application->created_at->toIso8601String(),
            'updated_at' => $application->updated_at?->toIso8601String(),
        ];
    }
}
