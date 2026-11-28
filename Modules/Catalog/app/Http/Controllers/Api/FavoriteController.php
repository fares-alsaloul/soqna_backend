<?php

namespace Modules\Catalog\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Http\Resources\ProductSummaryResource;
use Modules\Catalog\Http\Resources\PublicPresenter;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Services\PublicCatalog;

/**
 * The signed-in user's favorites. Always scoped to the current user, so there is no IDOR surface.
 * The primary key (user_id, product_id) prevents duplicates; adding twice is a no-op.
 */
class FavoriteController extends Controller
{
    public function __construct(private readonly PublicCatalog $catalog) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,50']]);

        $currency = $this->catalog->currency($request);
        $request->attributes->set(PublicPresenter::CURRENCY_ATTRIBUTE, $currency);

        $products = $this->catalog->products($currency->code)
            ->join('favorites', 'favorites.product_id', '=', 'products.id')
            ->where('favorites.user_id', $this->user($request)->id)
            ->orderByDesc('favorites.created_at')
            ->paginate((int) $request->query('per_page', '20'));

        return ApiResponse::success(ProductSummaryResource::collection($products));
    }

    public function store(Request $request, string $productId): JsonResponse
    {
        $product = Product::query()->where('public_id', $productId)->where('status', ProductStatus::Active)->firstOrFail();

        DB::table('favorites')->insertOrIgnore([
            'user_id' => $this->user($request)->id,
            'product_id' => $product->id,
            'created_at' => now(),
        ]);

        return ApiResponse::success();
    }

    public function destroy(Request $request, string $productId): JsonResponse
    {
        $product = Product::query()->where('public_id', $productId)->firstOrFail();

        DB::table('favorites')->where('user_id', $this->user($request)->id)->where('product_id', $product->id)->delete();

        return ApiResponse::success();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
