<?php

namespace Modules\Catalog\Support;

use Illuminate\Support\Facades\Cache;

/**
 * A per-product version number for caches built from product data (P12b: link previews).
 * The Catalog services bump it on every change to the product, its translations, prices or images,
 * so any cache key that includes the version is invalidated at once.
 */
final class ProductCacheVersion
{
    public static function get(int $productId): int
    {
        return (int) Cache::get(self::key($productId), 1);
    }

    public static function bump(int $productId): void
    {
        Cache::forever(self::key($productId), self::get($productId) + 1);
    }

    private static function key(int $productId): string
    {
        return 'catalog.product_version.'.$productId;
    }
}
