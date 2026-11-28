<?php

namespace Modules\Catalog\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Modules\Catalog\Http\Resources\Admin\AdminProductImageResource;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductImage;
use Modules\Catalog\Services\ProductImageService;
use Modules\Catalog\Services\ProductService;

/** Product images in the admin panel (products.view to read, products.manage to change). */
class ProductImageController extends Controller
{
    public function __construct(
        private readonly ProductImageService $images,
        private readonly ProductService $products,
    ) {}

    public function index(Product $product): JsonResponse
    {
        return ApiResponse::success(AdminProductImageResource::collection($this->ordered($product)));
    }

    public function store(Request $request, Product $product): JsonResponse
    {
        $this->products->assertNotArchived($product);

        $request->validate([
            'images' => ['required', 'array', 'min:1', 'max:'.(int) config('souqna.catalog.images.max_per_product')],
            // "mimes" checks the content (finfo), not the extension; the service also decodes each file.
            'images.*' => ['required', 'file', 'mimes:jpeg,png,webp', 'max:'.(int) config('souqna.catalog.images.max_kilobytes')],
        ]);

        /** @var list<UploadedFile> $files */
        $files = array_values($request->file('images'));
        $this->images->upload($product, $files);

        return ApiResponse::success(AdminProductImageResource::collection($this->ordered($product)), status: 201);
    }

    public function update(Request $request, Product $product, ProductImage $productImage): JsonResponse
    {
        $this->products->assertNotArchived($product);
        $request->validate(['is_primary' => ['required', 'accepted']]);

        $this->images->makePrimary($productImage);

        return ApiResponse::success(AdminProductImageResource::collection($this->ordered($product)));
    }

    public function reorder(Request $request, Product $product): JsonResponse
    {
        $this->products->assertNotArchived($product);
        $request->validate(['image_ids' => ['required', 'array'], 'image_ids.*' => ['integer', 'distinct']]);

        /** @var list<int> $ids */
        $ids = array_map('intval', $request->input('image_ids'));
        $this->images->reorder($product, $ids);

        return ApiResponse::success(AdminProductImageResource::collection($this->ordered($product)));
    }

    public function destroy(Product $product, ProductImage $productImage): JsonResponse
    {
        $this->products->assertNotArchived($product);
        $this->images->delete($productImage);

        return ApiResponse::success(AdminProductImageResource::collection($this->ordered($product)));
    }

    /** @return Collection<int, ProductImage> */
    private function ordered(Product $product)
    {
        return $product->productImages()->orderBy('sort_order')->orderBy('id')->get();
    }
}
