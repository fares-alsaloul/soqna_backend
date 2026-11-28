<?php

namespace Modules\Reels\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Modules\Catalog\Http\Resources\ProductSummaryResource;
use Modules\Catalog\Models\Product;
use Modules\Reels\Models\Reel;
use Modules\Reels\Models\ReelProduct;
use Modules\Reels\Services\ReelService;

/**
 * A published reel for the app (FR-110, FR-112). Each product is the catalog summary with the unified price and
 * availability read now in the display currency (BR-195, D-80), primary product first. No uploader or staff data.
 * The controller puts the products (keyed by id) and the liked reel ids in the request attributes.
 *
 * @mixin Reel
 */
class ReelResource extends JsonResource
{
    public const PRODUCTS = 'reels.products';

    public const LIKED = 'reels.liked';

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Collection<int, Product> $catalog */
        $catalog = $request->attributes->get(self::PRODUCTS, collect());
        /** @var list<int> $liked */
        $liked = $request->attributes->get(self::LIKED, []);
        $disk = Storage::disk(ReelService::disk());

        $products = [];
        foreach ($this->reelProducts->sortByDesc('is_primary') as $link) {
            /** @var ReelProduct $link */
            $product = $catalog->get($link->product_id);
            if ($product !== null) {
                $products[] = array_merge((new ProductSummaryResource($product))->toArray($request), ['is_primary' => (bool) $link->is_primary]);
            }
        }

        return [
            'id' => $this->public_id,
            'video_url' => $disk->url($this->video_path),
            'thumbnail_url' => $this->thumbnail_path === null ? null : $disk->url($this->thumbnail_path),
            'duration_seconds' => $this->duration_seconds,
            'likes_count' => (int) ($this->reel_likes_count ?? 0),
            'liked' => in_array($this->id, $liked, true),
            'share_count' => $this->share_count,
            'products' => $products,
            'published_at' => $this->published_at?->toIso8601String(),
        ];
    }
}
