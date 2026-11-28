<?php

namespace Modules\Catalog\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Catalog\Http\Resources\PublicPresenter;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\PricingService;
use Modules\Catalog\Services\ProductImageService;
use Modules\Inventory\Services\StockAvailability;

/** Admin view of a product: every translation and the management fields. Never used by the public API. */
class AdminProductResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Product $product */
        $product = $this->resource;

        return [
            'id' => $product->public_id,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'slug' => $product->slug,
            'category_id' => $product->category_id,
            'status' => $product->status->value,
            'is_marketable' => $product->is_marketable,
            // The main image, thumb variant, for the lists (null without an image).
            'image_url' => ($image = $product->loadMissing('primaryImage')->primaryImage) === null
                ? null
                : PublicPresenter::url(ProductImageService::variantPaths($image->path)['thumb']),
            // D-164: hidden from customers and marketers while this is 0 or less.
            'available_units' => array_key_exists('available_units', $product->getAttributes())
                ? (int) $product->getAttribute('available_units')
                : app(StockAvailability::class)->forProduct($product->id),
            // The regular YER price (a discount is shown apart, D-165).
            'price_yer' => array_key_exists('price_yer', $product->getAttributes())
                ? ($product->getAttribute('price_yer') === null ? null : bcadd((string) $product->getAttribute('price_yer'), '0', 0))
                : (fn ($p) => $p === null ? null : bcadd((string) $p->amount, '0', 0))(app(PricingService::class)->regularPrice($product, PricingService::BASE_CURRENCY)),
            // One product only (not the list): the price now in every active currency, computed from YER.
            'current_prices' => $this->when(
                ! array_key_exists('price_yer', $product->getAttributes()),
                fn () => app(PricingService::class)->currentPrices($product),
            ),
            'translations' => $product->productTranslations
                ->sortBy('locale')
                ->mapWithKeys(fn (ProductTranslation $t) => [$t->locale => [
                    'name' => $t->name,
                    'short_description' => $t->short_description,
                    'description' => $t->description,
                ]])
                ->all(),
            'created_by' => $product->created_by,
            'created_at' => $product->created_at->toIso8601String(),
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];
    }
}
