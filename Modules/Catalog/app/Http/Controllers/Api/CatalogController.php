<?php

namespace Modules\Catalog\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Modules\Catalog\Http\Resources\CategoryResource;
use Modules\Catalog\Http\Resources\ProductDetailResource;
use Modules\Catalog\Http\Resources\ProductSummaryResource;
use Modules\Catalog\Http\Resources\PublicPresenter;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PublicCatalog;

/** Public catalog: no authentication; names follow Accept-Language with Arabic fallback. */
class CatalogController extends Controller
{
    public function __construct(private readonly PublicCatalog $catalog) {}

    public function categories(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,200']]);

        $all = $this->catalog->visibleCategories();
        $perPage = (int) $request->query('per_page', '100');
        $page = (int) $request->query('page', '1');

        $paginator = new LengthAwarePaginator($all->forPage($page, $perPage)->values(), $all->count(), $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        return ApiResponse::success(CategoryResource::collection($paginator));
    }

    public function products(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['sometimes', 'string', 'max:100'],
            'category_id' => ['sometimes', 'integer'],
            'min_price' => ['sometimes', 'numeric', 'min:0'],
            'max_price' => ['sometimes', 'numeric', 'min:0'],
            'sort' => ['sometimes', Rule::in(['newest', 'price_asc', 'price_desc'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
        ]);

        $currency = $this->catalog->currency($request);
        $request->attributes->set(PublicPresenter::CURRENCY_ATTRIBUTE, $currency);
        $price = $this->catalog->priceSubQuery($currency->code);

        $query = $this->catalog->priced($this->catalog->products($currency->code), $currency->code)
            ->when(isset($validated['category_id']), fn (Builder $q) => $q->whereIn('category_id', $this->catalog->categoryWithDescendants((int) $validated['category_id'])))
            ->when(isset($validated['min_price']), fn (Builder $q) => $q->where($price, '>=', $validated['min_price']))
            ->when(isset($validated['max_price']), fn (Builder $q) => $q->where($price, '<=', $validated['max_price']))
            ->when(isset($validated['q']), function (Builder $q) use ($validated): void {
                $term = '%'.addcslashes((string) $validated['q'], '%_\\').'%';
                $q->whereHas('productTranslations', fn (Builder $t) => $t->where('name', 'like', $term));
            });

        match ($validated['sort'] ?? 'newest') {
            'price_asc' => $query->orderBy('current_price')->orderByDesc('products.id'),
            'price_desc' => $query->orderByDesc('current_price')->orderByDesc('products.id'),
            default => $query->orderByDesc('products.id'),
        };

        return ApiResponse::success(ProductSummaryResource::collection($query->paginate((int) ($validated['per_page'] ?? 20))));
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $currency = $this->catalog->currency($request);
        $request->attributes->set(PublicPresenter::CURRENCY_ATTRIBUTE, $currency);

        /** @var Product $product */
        $product = $this->catalog->products($currency->code)
            ->where('slug', $slug)
            ->with([
                'productImages' => fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
                'category.categoryTranslations',
            ])
            ->firstOrFail();

        return ApiResponse::success(new ProductDetailResource($product));
    }
}
