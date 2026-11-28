<?php

namespace Modules\Catalog\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Catalog\Http\Requests\Admin\CategoryRequest;
use Modules\Catalog\Http\Resources\Admin\AdminCategoryResource;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Services\CategoryImageService;
use Modules\Catalog\Services\CategoryService;

/** Category tree management in the admin panel (categories.manage). */
class CategoryController extends Controller
{
    public function __construct(
        private readonly CategoryService $categories,
        private readonly CategoryImageService $images,
    ) {}

    /** The whole tree as a flat list (parent_id links), ordered for display. */
    public function index(): JsonResponse
    {
        $list = Category::query()->with('categoryTranslations')->orderBy('sort_order')->orderBy('id')->get();

        return ApiResponse::success(AdminCategoryResource::collection($list));
    }

    public function show(Category $category): JsonResponse
    {
        return ApiResponse::success(new AdminCategoryResource($this->categories->load($category)));
    }

    public function store(CategoryRequest $request): JsonResponse
    {
        $category = $this->categories->create($request->attributesForSave(), $request->translations() ?? []);

        return ApiResponse::success(new AdminCategoryResource($category), status: 201);
    }

    public function update(CategoryRequest $request, Category $category): JsonResponse
    {
        $category = $this->categories->update($category, $request->attributesForSave(), $request->translations());

        return ApiResponse::success(new AdminCategoryResource($category));
    }

    /** The category's picture (multipart "image"): cropped to a square, replaces the old one. */
    public function storeImage(Request $request, Category $category): JsonResponse
    {
        $request->validate([
            // "mimes" checks the content (finfo), not the extension; the service also decodes the file.
            'image' => ['required', 'file', 'mimes:jpeg,png,webp', 'max:'.(int) config('souqna.catalog.images.max_kilobytes')],
        ]);

        return ApiResponse::success(new AdminCategoryResource($this->categories->load($this->images->upload($category, $request->file('image')))));
    }

    public function destroyImage(Category $category): JsonResponse
    {
        return ApiResponse::success(new AdminCategoryResource($this->categories->load($this->images->remove($category))));
    }

    public function destroy(Category $category): JsonResponse
    {
        $this->categories->delete($category);

        return ApiResponse::success();
    }
}
