<?php

namespace Modules\Catalog\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\CategoryTranslation;

/** Public category: translated name only, no management fields. */
class CategoryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Category $category */
        $category = $this->resource;
        /** @var CategoryTranslation|null $t */
        $t = PublicPresenter::translation($category->categoryTranslations);

        return [
            'id' => $category->id,
            'parent_id' => $category->parent_id,
            'slug' => $category->slug,
            'name' => $t?->name,
            'description' => $t?->description,
            'image_url' => PublicPresenter::url($category->image_path),
        ];
    }
}
