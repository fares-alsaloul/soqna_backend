<?php

namespace Modules\Referrals\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Catalog\Http\Resources\PublicPresenter;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Referrals\Models\ReferralLink;

/**
 * A marketer's own link with its share URL and a suggested share text (content proposed for the owner's approval).
 * The internal token is never shown; the share URL carries the short code (06-links.md).
 */
class ReferralLinkResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ReferralLink $link */
        $link = $this->resource;
        $product = $link->product;
        $url = self::url($product->slug ?? '', $link->short_code);

        /** @var ProductTranslation|null $t */
        $t = $product !== null && $product->relationLoaded('productTranslations') ? PublicPresenter::translation($product->productTranslations) : null;
        $price = $product?->getAttribute('current_price') !== null ? PublicPresenter::money($request, $product->getAttribute('current_price')) : null;

        return [
            'id' => $link->public_id,
            'product_id' => $product?->public_id,
            'product_name' => $t?->name,
            'short_code' => $link->short_code,
            'url' => $url,
            'status' => $link->status->value,
            'disabled_by_type' => $link->disabled_by_type,
            'clicks_count' => $link->clicks_count,
            'orders_count' => $link->orders_count,
            'share_text' => $t !== null && $price !== null ? __('referrals.share_text', [
                'name' => $t->name, 'price' => $price['amount'].' '.$price['currency'], 'url' => $url, 'code' => $link->short_code,
            ]) : null,
            'created_at' => $link->created_at->toIso8601String(),
        ];
    }

    public static function url(string $slug, string $shortCode): string
    {
        return config('souqna.referrals.share_base_url').'/p/'.rawurlencode($slug).'?r='.rawurlencode($shortCode);
    }
}
