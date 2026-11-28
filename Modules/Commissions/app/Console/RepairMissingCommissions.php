<?php

namespace Modules\Commissions\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Commissions\Services\CommissionStateMachine;
use Modules\Orders\Models\Order;

/**
 * Hourly safety net for F-01 (P26): a paid order whose commission creation failed after the payment committed gets
 * its commissions through the normal path (CommissionStateMachine::createForOrder). Idempotent. Orders whose
 * uncreated lines already have returns are reported for finance, never created automatically.
 */
class RepairMissingCommissions extends Command
{
    protected $signature = 'commissions:repair-missing';

    protected $description = 'Create the commissions of paid orders that never got them (a failure right after payment)';

    public function handle(CommissionStateMachine $commissions): int
    {
        ['repair' => $repair, 'review' => $review] = $commissions->ordersMissingCommissions();

        $created = 0;
        foreach ($repair as $id) {
            $created += count($commissions->repairOrder(Order::query()->findOrFail($id)));
        }
        if ($review->isNotEmpty()) {
            Log::warning('commissions.repair_needs_review', ['order_ids' => $review->all()]);
        }
        $this->info("Commissions created: {$created}. Orders for finance review: {$review->count()}.");

        return self::SUCCESS;
    }
}
