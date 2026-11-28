<?php

namespace Modules\Cart\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Cart\Models\Cart;
use Modules\Cart\Models\CartItem;

/**
 * D-166: deletes guest carts (no account) not changed for souqna.cart.guest_retention_days (90 by default,
 * as long as the web cart cookie lives). A device that comes back after that simply starts an empty cart.
 * Account carts are never touched. Runs daily from CartServiceProvider.
 */
class PruneGuestCarts extends Command
{
    protected $signature = 'carts:prune-guests';

    protected $description = 'Delete guest carts not changed for the retention period (D-166)';

    public function handle(): int
    {
        $days = max(1, (int) config('souqna.cart.guest_retention_days', 90));
        $cutoff = now()->subDays($days);
        $deleted = 0;

        Cart::query()
            ->whereNull('user_id')
            ->whereNotNull('guest_token_hash')
            ->where(fn ($q) => $q->where('updated_at', '<', $cutoff)
                ->orWhere(fn ($w) => $w->whereNull('updated_at')->where('created_at', '<', $cutoff)))
            ->select('id')
            ->chunkById(500, function ($carts) use (&$deleted): void {
                $ids = $carts->pluck('id')->all();
                DB::transaction(function () use ($ids): void {
                    CartItem::query()->whereIn('cart_id', $ids)->delete();
                    Cart::query()->whereIn('id', $ids)->delete();
                });
                $deleted += count($ids);
            });

        $this->info("Deleted {$deleted} guest cart(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
