<?php

namespace Modules\Inventory\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * P26 task 7: the stock ledger check. Changes nothing.
 *
 * 1. Each product_stock row equals the sum of its movements (on hand and reserved).
 * 2. Each movement's running balance (on_hand_after, reserved_after) follows from the movements before it.
 * 3. The reserved quantity equals the active reservations for that product and warehouse.
 * 4. Nothing is negative, and reserved never exceeds on hand.
 *
 * Exit code 1 when anything differs, like wallets:reconcile, so it can run in CI or a scheduled health check.
 */
class ReconcileInventory extends Command
{
    protected $signature = 'inventory:reconcile';

    protected $description = 'Recompute stock balances from the movements and reservations and compare them with product_stock';

    /** Effect of each movement type on [on hand, reserved] (StockService). */
    public const SIGNS = [
        'stock_in' => [1, 0], 'adjustment_in' => [1, 0], 'adjustment_out' => [-1, 0],
        'reservation' => [0, 1], 'reservation_release' => [0, -1], 'shipment_deduction' => [-1, -1],
        'refused_return' => [1, 0], 'return_restock' => [1, 0],
    ];

    public function handle(): int
    {
        $problems = [];
        $reserved = DB::table('stock_reservations')->where('status', 'active')
            ->groupBy('product_id', 'warehouse_id')
            ->selectRaw('product_id, warehouse_id, SUM(quantity) as q')
            ->get()->keyBy(fn ($r) => "{$r->product_id}:{$r->warehouse_id}");

        DB::table('product_stock')->orderBy('product_id')->orderBy('warehouse_id')->chunk(500, function ($rows) use (&$problems, $reserved): void {
            foreach ($rows as $row) {
                $key = "{$row->product_id}:{$row->warehouse_id}";
                [$onHand, $held] = [0, 0];
                $movements = DB::table('stock_movements')->where('product_id', $row->product_id)->where('warehouse_id', $row->warehouse_id)
                    ->orderBy('id')->get(['id', 'movement_type', 'quantity', 'on_hand_after', 'reserved_after']);
                foreach ($movements as $m) {
                    [$h, $r] = self::SIGNS[$m->movement_type] ?? [null, null];
                    if ($h === null) {
                        $problems[] = "movement {$m->id}: unknown type {$m->movement_type}";

                        continue;
                    }
                    $onHand += $h * (int) $m->quantity;
                    $held += $r * (int) $m->quantity;
                    if ([$onHand, $held] !== [(int) $m->on_hand_after, (int) $m->reserved_after]) {
                        $problems[] = "movement {$m->id} ({$key}): running balance {$m->on_hand_after}/{$m->reserved_after}, recomputed {$onHand}/{$held}";
                    }
                }
                if ([$onHand, $held] !== [(int) $row->quantity_on_hand, (int) $row->quantity_reserved]) {
                    $problems[] = "stock {$key}: row {$row->quantity_on_hand}/{$row->quantity_reserved}, movements {$onHand}/{$held}";
                }
                $active = (int) ($reserved[$key]->q ?? 0);
                if ($active !== (int) $row->quantity_reserved) {
                    $problems[] = "stock {$key}: reserved {$row->quantity_reserved}, active reservations {$active}";
                }
                if ((int) $row->quantity_on_hand < 0 || (int) $row->quantity_reserved < 0 || (int) $row->quantity_reserved > (int) $row->quantity_on_hand) {
                    $problems[] = "stock {$key}: invalid {$row->quantity_on_hand}/{$row->quantity_reserved}";
                }
            }
        });

        $rows = DB::table('product_stock')->count();
        $movements = DB::table('stock_movements')->count();
        if ($problems === []) {
            $this->info("Inventory reconciles: {$rows} stock rows, {$movements} movements.");

            return self::SUCCESS;
        }
        foreach ($problems as $p) {
            $this->error($p);
        }

        return self::FAILURE;
    }
}
