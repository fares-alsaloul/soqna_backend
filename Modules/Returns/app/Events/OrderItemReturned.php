<?php

namespace Modules\Returns\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Orders\Models\OrderItem;
use Modules\Returns\Models\ReturnRequest;

/** Goods of a line came back: quantity and amount from the price snapshot. P16 reverses that part of the commission (BR-080). */
class OrderItemReturned implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly OrderItem $item,
        public readonly ReturnRequest $return,
        public readonly int $quantity,
        public readonly string $amount,
    ) {}
}
