<?php

namespace Modules\Catalog\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Http\Requests\Admin\ProductIndexRequest;
use Modules\Catalog\Http\Requests\Admin\ProductPriceRequest;
use Modules\Catalog\Http\Requests\Admin\ProductRequest;
use Modules\Catalog\Http\Resources\Admin\AdminProductPriceResource;
use Modules\Catalog\Http\Resources\Admin\AdminProductResource;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PricingService;
use Modules\Catalog\Services\ProductService;
use Modules\Catalog\Services\PublicCatalog;
use Modules\Inventory\Services\StockAvailability;

/** Product management in the admin panel (products.view to read, products.manage to change). */
class ProductController extends Controller
{
    public function __construct(
        private readonly ProductService $products,
        private readonly PricingService $pricing,
    ) {}

    public function index(ProductIndexRequest $request): JsonResponse
    {
        // Stock and the YER price in the same query (no N+1); D-164 shows "out of stock" in the list.
        $query = Product::query()
            ->select('products.*')
            ->selectSub(app(StockAvailability::class)->subQuery(), 'available_units')
            ->selectSub(app(PublicCatalog::class)->regularPriceSubQuery(PricingService::BASE_CURRENCY), 'price_yer')
            ->with(['productTranslations', 'primaryImage'])
            ->when($request->validated('status'), fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($request->validated('category_id'), fn (Builder $q, int|string $c) => $q->where('category_id', $c))
            ->when($request->validated('stock') === 'out', fn (Builder $q) => $q
                ->where('status', '!=', ProductStatus::Archived)
                ->where(app(StockAvailability::class)->subQuery(), '<=', 0))
            ->when($request->validated('q'), function (Builder $q, string $term): void {
                $term = addcslashes($term, '%_\\');
                $q->where(fn (Builder $w) => $w
                    ->where('sku', 'like', $term.'%')
                    ->orWhere('barcode', $term)
                    ->orWhereHas('productTranslations', fn (Builder $t) => $t->where('name', 'like', '%'.$term.'%')));
            })
            ->orderByDesc('id');

        return ApiResponse::success(AdminProductResource::collection($query->paginate((int) $request->validated('per_page', 20))));
    }

    public function show(Product $product): JsonResponse
    {
        return ApiResponse::success(new AdminProductResource($this->products->load($product)));
    }

    public function store(ProductRequest $request): JsonResponse
    {
        $product = $this->products->create($request->attributesForSave(), $request->translations() ?? []);

        return ApiResponse::success(new AdminProductResource($product), status: 201);
    }

    public function update(ProductRequest $request, Product $product): JsonResponse
    {
        $product = $this->products->update($product, $request->attributesForSave(), $request->translations());

        return ApiResponse::success(new AdminProductResource($product));
    }

    public function archive(Product $product): JsonResponse
    {
        return ApiResponse::success(new AdminProductResource($this->products->archive($product)));
    }

    public function restore(Product $product): JsonResponse
    {
        return ApiResponse::success(new AdminProductResource($this->products->restore($product)));
    }

    /** The full, append-only price history, newest start first. */
    public function prices(Product $product): JsonResponse
    {
        $prices = $product->productPrices()->orderBy('currency')->orderByDesc('starts_at')->get();

        return ApiResponse::success(AdminProductPriceResource::collection($prices));
    }

    public function storePrice(ProductPriceRequest $request, Product $product): JsonResponse
    {
        $this->products->assertNotArchived($product);

        $startsAt = $request->validated('starts_at');
        $price = $this->pricing->setPrice(
            $product,
            strtoupper($request->string('currency')->toString()),
            $request->string('amount')->toString(),
            is_string($startsAt) ? Carbon::parse($startsAt) : null,
        );

        return ApiResponse::success(new AdminProductPriceResource($price), status: 201);
    }
}
