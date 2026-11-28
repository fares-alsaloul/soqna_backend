<?php

namespace Modules\Catalog\Services;

use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Catalog\Models\Category;

/** Admin management of the category tree (P09, permission categories.manage). */
class CategoryService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, array{name: string, description?: string|null}>  $translations  keyed by locale; Arabic is required (D-43)
     */
    public function create(array $attributes, array $translations): Category
    {
        $category = DB::transaction(function () use ($attributes, $translations): Category {
            $category = Category::query()->create($attributes);
            $this->syncTranslations($category, $translations);

            return $category;
        });

        $this->audit->record('categories.created', $category, after: $this->snapshot($category));

        return $this->load($category);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, array{name: string, description?: string|null}>|null  $translations
     */
    public function update(Category $category, array $attributes, ?array $translations): Category
    {
        if (array_key_exists('parent_id', $attributes) && $attributes['parent_id'] !== null) {
            $this->assertNoCycle($category, (int) $attributes['parent_id']);
        }

        $before = $this->snapshot($category);

        DB::transaction(function () use ($category, $attributes, $translations): void {
            $category->fill($attributes)->save();

            if ($translations !== null) {
                $this->syncTranslations($category, $translations);
            }
        });

        $this->audit->record('categories.updated', $category, before: $before, after: $this->snapshot($category->refresh()));

        return $this->load($category);
    }

    /** Only an empty category (no sub-categories, no products) can be deleted; otherwise deactivate it. */
    public function delete(Category $category): void
    {
        if (Category::query()->where('parent_id', $category->id)->exists() || $category->products()->exists()) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'catalog.category_not_empty');
        }

        $before = $this->snapshot($category);

        DB::transaction(function () use ($category): void {
            $category->categoryTranslations()->delete();
            $category->delete();
        });

        $this->audit->record('categories.deleted', $category, before: $before);
    }

    public function load(Category $category): Category
    {
        return $category->load('categoryTranslations');
    }

    /** A category cannot become its own parent or a child of one of its descendants. */
    private function assertNoCycle(Category $category, int $parentId): void
    {
        $seen = [];
        $current = $parentId;

        while ($current !== null) {
            if ($current === $category->id || isset($seen[$current])) {
                throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [
                    'parent_id' => [__('catalog.category_cycle')],
                ]);
            }

            $seen[$current] = true;
            $parent = Category::query()->whereKey($current)->value('parent_id');
            $current = $parent === null ? null : (int) $parent;
        }
    }

    /** @param  array<string, array{name: string, description?: string|null}>  $translations */
    private function syncTranslations(Category $category, array $translations): void
    {
        foreach ($translations as $locale => $values) {
            $category->categoryTranslations()->updateOrCreate(
                ['locale' => $locale],
                ['name' => $values['name'], 'description' => $values['description'] ?? null],
            );
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(Category $category): array
    {
        return [
            'parent_id' => $category->parent_id,
            'slug' => $category->slug,
            'sort_order' => $category->sort_order,
            'is_active' => $category->is_active,
            'translations' => $category->categoryTranslations()->orderBy('locale')->pluck('name', 'locale')->all(),
        ];
    }
}
