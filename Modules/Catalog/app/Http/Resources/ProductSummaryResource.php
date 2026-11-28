<?php

namespace Modules\Catalog\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\ProductImageService;
use Modules\Reviews\Services\ReviewService;

/**
 * Public product card (contract ProductSummary). Only public fields: no SKU, status, flags or audit data.
 * The price is the unified price for everyone (D-80), always with its currency.
 */
class ProductSummaryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Product $product */
        $product = $this->resource;
        /** @var ProductTranslation|null $t */
        $t = PublicPresenter::translation($product->productTranslations);
        $image = $product->primaryImage;

        return [
            'id' => $product->public_id,
            'slug' => $product->slug,
            'name' => $t?->name,
            'short_description' => $t?->short_description,
            'image_url' => $image === null ? null : PublicPresenter::url(ProductImageService::variantPaths($image->path)['thumb']),
            'price' => PublicPresenter::money($request, $product->getAttribute('current_price')),
            ...PublicPresenter::discount($request, $product->getAttribute('current_price'), $product->getAttribute('regular_price')),
            'availability' => PublicPresenter::availability($product->getAttribute('available_units')),
            'rating' => app(ReviewService::class)->forProduct($product), // visible reviews (D-51, D-133)
        ];
    }
}
