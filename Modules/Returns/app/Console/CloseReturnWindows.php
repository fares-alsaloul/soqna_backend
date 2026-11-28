<?php

namespace Modules\Returns\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Returns\Enums\ReturnRequestStatus;
use Modules\Returns\Events\ReturnWindowClosed;

/**
 * Scheduled hourly (P15): announces ReturnWindowClosed for delivered orders whose stored return window ended
 * (D-108) and that have no return still open (requested, approved, or received awaiting its refund). Each order
 * is announced once, guarded by orders.return_window_closed_at. An order with an open return waits until it closes.
 * Changes no balance: P16 listens.
 */
class CloseReturnWindows extends Command
{
    protected $signature = 'returns:close-windows';

    protected $description = 'Announce ReturnWindowClosed once for delivered orders whose return window ended with no open return';

    private const OPEN = [ReturnRequestStatus::Requested, ReturnRequestStatus::Approved, ReturnRequestStatus::Received];

    public function handle(): int
    {
        $open = array_map(fn (ReturnRequestStatus $s) => $s->value, self::OPEN);
        $ids = Order::query()
            ->where('status', OrderStatus::Delivered)
            ->whereNull('return_window_closed_at')
            ->where('return_window_ends_at', '<', now())
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('returns as r')->whereColumn('r.order_id', 'orders.id')->whereIn('r.status', $open))
            ->orderBy('id')->limit(1000)->pluck('id');

        $closed = 0;
        foreach ($ids as $id) {
            $order = DB::transaction(function () use ($id, $open): ?Order {
                $order = Order::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $hasOpen = DB::table('returns')->where('order_id', $id)->whereIn('status', $open)->exists();
                if ($order->return_window_closed_at !== null || $hasOpen) {
                    return null; // another run, or a return opened meanwhile
                }
                $order->forceFill(['return_window_closed_at' => now()])->save();
                ReturnWindowClosed::dispatch($order); // after commit

                return $order;
            });
            if ($order !== null) {
                $closed++;
            }
        }

        $this->info("Closed return windows: {$closed}");

        return self::SUCCESS;
    }
}
