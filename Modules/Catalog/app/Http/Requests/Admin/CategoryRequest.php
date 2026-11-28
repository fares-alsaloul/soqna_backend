<?php

namespace Modules\Catalog\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Catalog\Models\Category;
use Modules\Settings\Models\Language;

/**
 * POST /admin/categories and PATCH /admin/categories/{categoryId}.
 * Arabic content is required, other active languages are optional (D-43).
 */
class CategoryRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $category = $this->route('category');
        $ignoreId = $category instanceof Category ? $category->id : null;

        /** @var list<string> $locales */
        $locales = Language::query()->where('is_active', true)->pluck('code')->all();

        return [
            'parent_id' => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id')],
            'slug' => [
                $creating ? 'required' : 'sometimes', 'string', 'max:150', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('categories', 'slug')->ignore($ignoreId),
            ],
            'sort_order' => ['sometimes', 'integer', 'between:-32768,32767'],
            'is_active' => ['sometimes', 'boolean'],
            'translations' => [$creating ? 'required' : 'sometimes', 'array:'.implode(',', $locales)],
            'translations.ar' => [$creating ? 'required' : 'sometimes', 'array'],
            'translations.*' => ['array:name,description'],
            'translations.*.name' => ['required', 'string', 'max:150'],
            'translations.*.description' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }

    /** @return array<string, mixed> */
    public function attributesForSave(): array
    {
        return $this->safe()->only(['parent_id', 'slug', 'sort_order', 'is_active']);
    }

    /** @return array<string, array{name: string, description?: string|null}>|null */
    public function translations(): ?array
    {
        /** @var array<string, array{name: string, description?: string|null}>|null $translations */
        $translations = $this->validated('translations');

        return $translations;
    }
}
