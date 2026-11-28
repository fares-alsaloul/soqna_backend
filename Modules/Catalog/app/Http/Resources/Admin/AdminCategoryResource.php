<?php

namespace Modules\Catalog\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Catalog\Http\Resources\PublicPresenter;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\CategoryTranslation;

/** Admin view of a category: every translation and the management fields. */
class AdminCategoryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Category $category */
        $category = $this->resource;

        return [
            'id' => $category->id,
            'parent_id' => $category->parent_id,
            'slug' => $category->slug,
            'image_path' => $category->image_path,
            'image_url' => PublicPresenter::url($category->image_path),
            'sort_order' => $category->sort_order,
            'is_active' => $category->is_active,
            'translations' => $category->categoryTranslations
                ->sortBy('locale')
                ->mapWithKeys(fn (CategoryTranslation $t) => [$t->locale => ['name' => $t->name, 'description' => $t->description]])
                ->all(),
            'created_at' => $category->created_at->toIso8601String(),
            'updated_at' => $category->updated_at?->toIso8601String(),
        ];
    }
}
