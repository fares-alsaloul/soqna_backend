<?php

namespace Modules\Promotions\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use Modules\Promotions\Models\PromoAd;

/** A live ad for the app and the store: the image in the request language (Arabic when no English image). */
class PromoAdResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var array{ad: PromoAd, link: array<string, mixed>} $item */
        $item = $this->resource;
        $ad = $item['ad'];
        $disk = Storage::disk((string) config('promotions.images.disk'));
        $en = app()->getLocale() === 'en' && $ad->image_en_path !== null;

        return [
            'id' => $ad->public_id,
            'image' => [
                'url' => $disk->url($en ? (string) $ad->image_en_path : $ad->image_path),
                'small_url' => $disk->url($en ? (string) $ad->image_en_small_path : $ad->image_small_path),
                'width' => $en ? $ad->image_en_width : $ad->image_width,
                'height' => $en ? $ad->image_en_height : $ad->image_height,
            ],
            'link' => $item['link'],
            'frequency' => $ad->frequency->value,
            'frequency_days' => $ad->frequency_days,
            'auto_close_seconds' => $ad->auto_close_seconds,
            'ends_at' => $ad->ends_at?->toIso8601String(),
        ];
    }
}
