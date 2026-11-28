<?php

namespace Modules\Catalog\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductImage;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\ProductImageService;
use Modules\Inventory\Services\StockAvailability;
use Modules\Reviews\Services\ReviewService;

/**
 * Public product details (contract ProductDetail). The price is null when the product has no price
 * in the display currency: it cannot be bought in that currency (BR-127). Stock arrives in P10.
 */
class ProductDetailResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Product $product */
        $product = $this->resource;
        /** @var ProductTranslation|null $t */
        $t = PublicPresenter::translation($product->productTranslations);
        $price = PublicPresenter::money($request, $product->getAttribute('current_price'));
        $availability = PublicPresenter::availability($product->getAttribute('available_units'));

        return [
            'id' => $product->public_id,
            'slug' => $product->slug,
            'name' => $t?->name,
            'short_description' => $t?->short_description,
            'description' => $t?->description,
            'category' => $product->category === null ? null : new CategoryResource($product->category),
            'images' => $product->productImages->map(fn (ProductImage $image) => [
                'url' => PublicPresenter::url(ProductImageService::variantPaths($image->path)['medium']),
                'thumb_url' => PublicPresenter::url(ProductImageService::variantPaths($image->path)['thumb']),
                'is_primary' => $image->is_primary,
            ])->values()->all(),
            'price' => $price,
            ...PublicPresenter::discount($request, $product->getAttribute('current_price'), $product->getAttribute('regular_price')),
            'is_purchasable' => $price !== null && $availability !== StockAvailability::OUT_OF_STOCK,
            'in_stock' => $availability !== StockAvailability::OUT_OF_STOCK,
            'availability' => $availability,
            'rating' => app(ReviewService::class)->forProduct($product), // visible reviews (D-51, D-133)
        ];
    }
}
