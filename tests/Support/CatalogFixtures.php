<?php

namespace Tests\Support;

use DateTimeInterface;
use Modules\Catalog\Models\Product;
use Modules\Currency\Models\ExchangeRate;
use Modules\Inventory\Models\ProductStock;
use Modules\Inventory\Models\Warehouse;

/**
 * Test helpers for D-164: a product is only shown with stock, and a non-YER price is the YER price
 * × the YER→currency exchange rate in force.
 */
trait CatalogFixtures
{
    /** Sets the on-hand quantity in the first active warehouse (created when there is none). */
    protected function giveStock(Product $product, int $quantity = 10): void
    {
        $warehouse = Warehouse::query()->where('is_active', true)->orderBy('priority')->first() ?? Warehouse::factory()->create();

        if (ProductStock::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->exists()) {
            ProductStock::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)
                ->update(['quantity_on_hand' => $quantity]);

            return;
        }

        ProductStock::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'quantity_on_hand' => $quantity,
        ]);
    }

    /** A YER→currency rate in force from yesterday for 30 days (YER price × rate = the price). */
    protected function yerRate(string $currency, string $rate, ?DateTimeInterface $validFrom = null): ExchangeRate
    {
        return ExchangeRate::factory()->create([
            'from_currency' => 'YER',
            'to_currency' => $currency,
            'rate' => $rate,
            'valid_from' => $validFrom ?? now()->subDay(),
            'expires_at' => now()->addDays(30),
        ]);
    }
}
