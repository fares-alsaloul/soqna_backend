<?php

namespace Modules\Catalog\Services;

use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Events\ProductStatusChanged;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Support\ProductCacheVersion;

/**
 * Admin management of products (P09, permission products.manage).
 *
 * The store is the only seller: there is no reseller price, purchase price or reseller catalog (D-02, D-80).
 * Archived products are read-only until restored (they return as inactive).
 */
class ProductService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, array{name: string, short_description?: string|null, description?: string|null}>  $translations
     */
    public function create(array $attributes, array $translations): Product
    {
        $status = $this->status($attributes);
        if ($status === ProductStatus::Active) {
            // A new product has no price yet, so it cannot be sold in any currency (BR-127).
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'catalog.product_activation_needs_price');
        }

        $product = DB::transaction(function () use ($attributes, $translations, $status): Product {
            $generateSku = blank($attributes['sku'] ?? null);
            $generateSlug = blank($attributes['slug'] ?? null);
            $product = new Product;
            $product->fill($attributes);
            $product->forceFill([
                // D-164: the product code and the link name are made by the system when left empty.
                // A unique placeholder first; the readable code needs the id.
                'sku' => $generateSku ? 'TMP-'.Str::ulid() : $attributes['sku'],
                'slug' => $generateSlug ? 'p-'.Str::lower((string) Str::ulid()) : $attributes['slug'],
                'status' => $status ?? ProductStatus::Draft,
                'created_by' => auth()->id(),
            ])->save();
            if ($generateSku || $generateSlug) {
                $product->forceFill(array_filter([
                    'sku' => $generateSku ? $this->freeCode('sku', sprintf('SQ-%06d', $product->id)) : null,
                    'slug' => $generateSlug ? $this->freeCode('slug', 'p-'.$product->id) : null,
                ]))->save();
            }
            $this->syncTranslations($product, $translations);

            // Load database defaults (is_marketable) into the model.
            return $product->refresh();
        });

        $this->audit->record('products.created', $product, after: $this->snapshot($product));

        return $this->load($product);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, array{name: string, short_description?: string|null, description?: string|null}>|null  $translations
     */
    public function update(Product $product, array $attributes, ?array $translations): Product
    {
        $this->assertNotArchived($product);

        $status = $this->status($attributes);
        if ($status === ProductStatus::Active && ! $product->productPrices()->where('currency', PricingService::BASE_CURRENCY)->exists()) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'catalog.product_activation_needs_price');
        }

        $before = $this->snapshot($product);

        DB::transaction(function () use ($product, $attributes, $translations, $status): void {
            $product->fill($attributes);
            if ($status !== null) {
                $product->forceFill(['status' => $status]);
            }
            $product->save();

            if ($translations !== null) {
                $this->syncTranslations($product, $translations);
            }
        });

        ProductCacheVersion::bump($product->id);
        $this->audit->record('products.updated', $product, before: $before, after: $this->snapshot($product->refresh()));
        if ($product->status->value !== $before['status']) {
            ProductStatusChanged::dispatch($product->id, ProductStatus::from($before['status']), $product->status);
        }

        return $this->load($product);
    }

    public function archive(Product $product): Product
    {
        $this->assertNotArchived($product);

        return $this->changeStatus($product, ProductStatus::Archived, 'products.archived');
    }

    public function restore(Product $product): Product
    {
        if ($product->status !== ProductStatus::Archived) {
            throw ApiException::fromCode(ErrorCode::ConflictState);
        }

        return $this->changeStatus($product, ProductStatus::Inactive, 'products.restored');
    }

    public function assertNotArchived(Product $product): void
    {
        if ($product->status === ProductStatus::Archived) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'catalog.product_archived');
        }
    }

    public function load(Product $product): Product
    {
        return $product->load(['productTranslations', 'category.categoryTranslations']);
    }

    private function changeStatus(Product $product, ProductStatus $status, string $action): Product
    {
        $from = $product->status;
        $before = ['status' => $from->value];
        $product->forceFill(['status' => $status])->save();
        ProductCacheVersion::bump($product->id);
        $this->audit->record($action, $product, before: $before, after: ['status' => $status->value]);
        if ($from !== $status) {
            ProductStatusChanged::dispatch($product->id, $from, $status);
        }

        return $this->load($product);
    }

    /** @param  array<string, mixed>  $attributes */
    private function status(array $attributes): ?ProductStatus
    {
        $value = $attributes['status'] ?? null;

        return is_string($value) ? ProductStatus::from($value) : null;
    }

    /** The wanted value, or the same with -2, -3 … when another product already uses it. */
    private function freeCode(string $column, string $wanted): string
    {
        $value = $wanted;
        for ($n = 2; Product::query()->where($column, $value)->exists(); $n++) {
            $value = $wanted.'-'.$n;
        }

        return $value;
    }

    /** @param  array<string, array{name: string, short_description?: string|null, description?: string|null}>  $translations */
    private function syncTranslations(Product $product, array $translations): void
    {
        foreach ($translations as $locale => $values) {
            $product->productTranslations()->updateOrCreate(['locale' => $locale], [
                'name' => $values['name'],
                'short_description' => $values['short_description'] ?? null,
                'description' => $values['description'] ?? null,
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(Product $product): array
    {
        return [
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'slug' => $product->slug,
            'category_id' => $product->category_id,
            'status' => $product->status->value,
            'is_marketable' => $product->is_marketable,
            'translations' => $product->productTranslations()->orderBy('locale')->pluck('name', 'locale')->all(),
        ];
    }
}
