<?php

namespace Modules\Inventory\Services;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Public stock status for the catalog (P10, task 6): in_stock / limited / out_of_stock.
 * Exact quantities never leave the admin API. "limited" means available ≤ the configured threshold
 * (souqna.inventory.limited_threshold, 5 by default, approved by the owner on 2026-11-22).
 */
class StockAvailability
{
    public const IN_STOCK = 'in_stock';

    public const LIMITED = 'limited';

    public const OUT_OF_STOCK = 'out_of_stock';

    /**
     * Sub-query for a product list: available units (on hand − reserved) over active warehouses.
     * Used with selectSub(), so a list costs no extra query per product.
     *
     * @return \Closure(QueryBuilder): void
     */
    public function subQuery(string $productIdColumn = 'products.id'): \Closure
    {
        return function (QueryBuilder $q) use ($productIdColumn): void {
            $q->selectRaw('COALESCE(SUM(product_stock.quantity_on_hand - product_stock.quantity_reserved), 0)')
                ->from('product_stock')
                ->join('warehouses', 'warehouses.id', '=', 'product_stock.warehouse_id')
                ->where('warehouses.is_active', true)
                ->whereColumn('product_stock.product_id', $productIdColumn);
        };
    }

    /** Available units of one product over active warehouses (admin only). */
    public function forProduct(int $productId): int
    {
        return (int) DB::table('product_stock')
            ->join('warehouses', 'warehouses.id', '=', 'product_stock.warehouse_id')
            ->where('warehouses.is_active', true)
            ->where('product_stock.product_id', $productId)
            ->sum(DB::raw('product_stock.quantity_on_hand - product_stock.quantity_reserved'));
    }

    public function status(int $available): string
    {
        return match (true) {
            $available <= 0 => self::OUT_OF_STOCK,
            $available <= (int) config('souqna.inventory.limited_threshold') => self::LIMITED,
            default => self::IN_STOCK,
        };
    }
}
