<?php

namespace Modules\Commissions\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Commissions\Enums\CommissionStatus;
use Modules\Commissions\Services\CommissionStateMachine;
use Modules\Orders\Models\Order;

/**
 * Hourly safety net for D-14: an Approved commission whose order's return window already closed becomes
 * Available as soon as nothing blocks it (a dispute closed or a hold lifted after ReturnWindowClosed). Idempotent.
 */
class MakeCommissionsAvailable extends Command
{
    protected $signature = 'commissions:make-available';

    protected $description = 'Move Approved commissions to Available for orders whose return window closed and nothing blocks them';

    public function handle(CommissionStateMachine $commissions): int
    {
        $orderIds = DB::table('commissions as c')
            ->join('order_items as i', 'i.id', '=', 'c.order_item_id')
            ->join('orders as o', 'o.id', '=', 'i.order_id')
            ->where('c.status', CommissionStatus::Approved->value)->where('c.review_hold', false)
            ->whereNotNull('o.return_window_closed_at')
            ->distinct()->orderBy('o.id')->limit(1000)->pluck('o.id');

        $before = DB::table('commissions')->where('status', CommissionStatus::Available->value)->count();
        foreach ($orderIds as $id) {
            $commissions->makeAvailableForOrder(Order::query()->findOrFail($id));
        }
        $made = DB::table('commissions')->where('status', CommissionStatus::Available->value)->count() - $before;
        $this->info("Commissions made available: {$made}");

        return self::SUCCESS;
    }
}
