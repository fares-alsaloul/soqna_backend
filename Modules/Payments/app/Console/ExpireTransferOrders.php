<?php

namespace Modules\Payments\Console;

use Illuminate\Console\Command;
use Modules\Payments\Services\TransferService;

/** Scheduled every five minutes: cancels wallet-transfer orders whose submission window ended (D-100). */
class ExpireTransferOrders extends Command
{
    protected $signature = 'payments:expire-transfers';

    protected $description = 'Cancel wallet-transfer orders with no transfer submitted within the window, and free their stock';

    public function handle(TransferService $transfers): int
    {
        $count = $transfers->expireOverdue();
        $this->info("Expired orders: {$count}");

        return self::SUCCESS;
    }
}
