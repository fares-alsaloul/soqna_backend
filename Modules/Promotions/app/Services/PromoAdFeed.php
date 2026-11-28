<?php

namespace Modules\Promotions\Services;

use Illuminate\Support\Collection;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Promotions\Enums\PromoAudience;
use Modules\Promotions\Enums\PromoLinkType;
use Modules\Promotions\Enums\PromoPlacement;
use Modules\Promotions\Models\PromoAd;

/**
 * The ads a shopper may see now (D-162): enabled, inside their dates, for this audience, highest
 * priority first. How often one device sees an ad again is left to the app and the store.
 */
class PromoAdFeed
{
    /** @return Collection<int, array{ad: PromoAd, link: array<string, mixed>}> */
    public function for(bool $signedIn, PromoPlacement $placement = PromoPlacement::Popup): Collection
    {
        $audiences = [PromoAudience::All->value, $signedIn ? PromoAudience::SignedIn->value : PromoAudience::Guests->value];

        $ads = PromoAd::query()->live()->whereIn('audience', $audiences)
            ->where('placement', $placement->value)
            ->orderByDesc('priority')->orderByDesc('id')
            ->limit((int) config($placement === PromoPlacement::Banner ? 'promotions.banner_limit' : 'promotions.feed_limit'))
            ->get();

        return $ads->map(fn (PromoAd $ad) => ['ad' => $ad, 'link' => $this->link($ad)]);
    }

    /**
     * Where a tap goes, resolved now: a product or category that is no longer active gives no link
     * (the ad still shows, a tap just closes it).
     *
     * @return array<string, mixed>
     */
    private function link(PromoAd $ad): array
    {
        $value = (string) $ad->link_value;

        return match ($ad->link_type) {
            PromoLinkType::Product => ($slug = Product::query()->where('public_id', $value)->where('status', ProductStatus::Active)->value('slug'))
                ? ['type' => 'product', 'product_id' => $value, 'product_slug' => $slug]
                : ['type' => 'none'],
            PromoLinkType::Category => Category::query()->whereKey((int) $value)->where('is_active', true)->exists()
                ? ['type' => 'category', 'category_id' => (int) $value]
                : ['type' => 'none'],
            PromoLinkType::Path => ['type' => 'path', 'path' => $value],
            PromoLinkType::Url => ['type' => 'url', 'url' => $value],
            PromoLinkType::None => ['type' => 'none'],
        };
    }
}
