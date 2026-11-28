<?php

namespace Modules\Catalog\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Catalog\Enums\ProductStatus;

/**
 * A product's status changed (P09b, D-148). Sent after commit. Reels listen to hide a published reel that has
 * no active product left.
 */
class ProductStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $productId,
        public readonly ProductStatus $from,
        public readonly ProductStatus $to,
    ) {}
}
