<?php

namespace Modules\Inventory\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Available stock (on hand − reserved) of a product in a warehouse fell to or below its reorder level.
 * Sent once when the level is crossed, not on every later decrease; only for rows with a reorder level.
 */
class StockLow implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $productId,
        public readonly int $warehouseId,
        public readonly int $available,
        public readonly int $reorderLevel,
    ) {}
}
