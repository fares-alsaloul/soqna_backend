<?php

namespace Modules\Promotions\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use Modules\Promotions\Models\PromoAd;

/** A promo ad with everything the admin panel edits, its computed status and its image URLs. */
class AdminPromoAdResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var PromoAd $ad */
        $ad = $this->resource;
        $disk = Storage::disk((string) config('promotions.images.disk'));

        return [
            'id' => $ad->public_id,
            'name' => $ad->name,
            'status' => $ad->status(),
            'image' => ['url' => $disk->url($ad->image_path), 'small_url' => $disk->url($ad->image_small_path), 'width' => $ad->image_width, 'height' => $ad->image_height],
            'image_en' => $ad->image_en_path === null ? null : [
                'url' => $disk->url($ad->image_en_path),
                'small_url' => $disk->url((string) $ad->image_en_small_path),
                'width' => $ad->image_en_width,
                'height' => $ad->image_en_height,
            ],
            'placement' => $ad->placement->value,
            'link_type' => $ad->link_type->value,
            'link_value' => $ad->link_value,
            'audience' => $ad->audience->value,
            'frequency' => $ad->frequency->value,
            'frequency_days' => $ad->frequency_days,
            'auto_close_seconds' => $ad->auto_close_seconds,
            'starts_at' => $ad->starts_at->toIso8601String(),
            'ends_at' => $ad->ends_at?->toIso8601String(),
            'is_active' => $ad->is_active,
            'priority' => $ad->priority,
            'created_at' => $ad->created_at?->toIso8601String(),
            'updated_at' => $ad->updated_at?->toIso8601String(),
        ];
    }
}
