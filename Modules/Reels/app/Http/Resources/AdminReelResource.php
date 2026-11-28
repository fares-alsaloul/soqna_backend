<?php

namespace Modules\Reels\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use Modules\Reels\Models\Reel;
use Modules\Reels\Models\ReelProduct;
use Modules\Reels\Services\ReelService;

/**
 * A reel in the admin panel with its products and counters (FR-111). views_count and likes_count are loaded
 * with withCount; share_count is the stored counter (D-146).
 *
 * @mixin Reel
 */
class AdminReelResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $disk = Storage::disk(ReelService::disk());

        return [
            'id' => $this->public_id,
            'status' => $this->status->value,
            'video_url' => $disk->url($this->video_path),
            'thumbnail_url' => $this->thumbnail_path === null ? null : $disk->url($this->thumbnail_path),
            'duration_seconds' => $this->duration_seconds,
            'size_bytes' => $this->size_bytes,
            'sort_order' => $this->sort_order,
            'products' => $this->reelProducts->sortByDesc('is_primary')->values()->map(fn (ReelProduct $link): array => [
                'id' => $link->product->public_id,
                'slug' => $link->product->slug,
                'status' => $link->product->status->value,
                'is_primary' => (bool) $link->is_primary,
            ])->all(),
            'views_count' => (int) ($this->reel_views_count ?? 0),
            'likes_count' => (int) ($this->reel_likes_count ?? 0),
            'share_count' => $this->share_count,
            'uploaded_by' => (int) $this->uploaded_by,
            'published_at' => $this->published_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
