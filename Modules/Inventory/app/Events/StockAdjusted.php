<?php

namespace Modules\Inventory\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Inventory\Models\StockMovement;

/** A manual stock adjustment was recorded (adjustment_in or adjustment_out). Sent after the transaction commits. */
class StockAdjusted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly StockMovement $movement) {}
}
