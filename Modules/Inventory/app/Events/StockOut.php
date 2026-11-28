<?php

namespace Modules\Inventory\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * D-167: available stock of a product in a warehouse fell from above zero to zero or below. The listener checks
 * the product's total over active warehouses: at zero it is hidden from customers and marketers (D-164).
 */
class StockOut implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $productId,
        public readonly int $warehouseId,
    ) {}
}
