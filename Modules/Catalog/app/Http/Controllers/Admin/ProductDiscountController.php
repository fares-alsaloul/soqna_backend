<?php

namespace Modules\Catalog\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\Catalog\Http\Resources\Admin\AdminProductDiscountResource;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductDiscount;
use Modules\Catalog\Services\ProductDiscountService;

/** Product discounts in the admin panel (D-165): products.view to read, prices.manage to change. */
class ProductDiscountController extends Controller
{
    public function __construct(private readonly ProductDiscountService $discounts) {}

    public function index(Product $product): JsonResponse
    {
        $rows = ProductDiscount::query()->with('createdBy:id,name')
            ->where('product_id', $product->id)
            ->orderByDesc('starts_at')->orderByDesc('id')
            ->limit(100)->get();

        return ApiResponse::success(AdminProductDiscountResource::collection($rows));
    }

    public function store(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'sale_amount_yer' => ['required', 'string', 'max:20'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $discount = $this->discounts->create(
            $product,
            trim((string) $data['sale_amount_yer']),
            isset($data['starts_at']) ? Carbon::parse($data['starts_at']) : null,
            isset($data['ends_at']) ? Carbon::parse($data['ends_at']) : null,
        );

        return ApiResponse::success(new AdminProductDiscountResource($discount->load('createdBy:id,name')), status: 201);
    }

    public function stop(Product $product, ProductDiscount $discount): JsonResponse
    {
        return ApiResponse::success(new AdminProductDiscountResource($this->discounts->stop($discount)->load('createdBy:id,name')));
    }
}
