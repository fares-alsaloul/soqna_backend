<?php

namespace Tests\Unit\Inventory;

use App\Support\Api\ApiException;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Models\Product;
use Modules\Inventory\Enums\StockMovementMovementType as Type;
use Modules\Inventory\Enums\StockReservationStatus;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\StockReservation;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Models\OrderItem;
use Tests\TestCase;

/** P10: StockService is the only way to change stock; every change is a movement. */
class StockServiceTest extends TestCase
{
    use RefreshDatabase;

    private StockService $stock;

    private Product $product;

    private Warehouse $main;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->stock = app(StockService::class);
        $this->product = Product::factory()->create();
        $this->main = Warehouse::factory()->create(['priority' => 1, 'is_active' => true]);
    }

    private function item(int $quantity = 1): OrderItem
    {
        return OrderItem::factory()->create([
            'product_id' => $this->product->id,
            'quantity' => $quantity,
            'unit_price' => '100.00',
            'line_total' => number_format(100 * $quantity, 2, '.', ''),
        ]);
    }

    /** @return array{0: int, 1: int} on hand, reserved */
    private function balance(?Warehouse $warehouse = null): array
    {
        $row = DB::table('product_stock')->where('product_id', $this->product->id)->where('warehouse_id', ($warehouse ?? $this->main)->id)->first();

        return [(int) ($row->quantity_on_hand ?? 0), (int) ($row->quantity_reserved ?? 0)];
    }

    private function assertApiError(int $status, callable $call, ?string $code = null): void
    {
        try {
            $call();
            $this->fail("Expected HTTP {$status}");
        } catch (ApiException $e) {
            $this->assertSame($status, $e->status);
            if ($code !== null) {
                $this->assertSame($code, $e->errorCode);
            }
        }
    }

    public function test_receive_reserve_commit_cycle(): void
    {
        $this->stock->receive($this->product, $this->main, 10);
        $reservation = $this->stock->reserve($this->item(3));

        $this->assertSame([10, 3], $this->balance());
        $this->assertSame(7, $this->stock->available($this->product));

        $this->stock->commit($reservation);
        $this->assertSame([7, 0], $this->balance());
        $this->assertSame(StockReservationStatus::Consumed, $reservation->refresh()->status);

        $last = StockMovement::query()->latest('id')->firstOrFail();
        $this->assertSame(Type::ShipmentDeduction, $last->movement_type);
        $this->assertSame([7, 0], [$last->on_hand_after, $last->reserved_after]);
    }

    public function test_reserve_more_than_available_is_rejected(): void
    {
        $this->stock->receive($this->product, $this->main, 2);

        $this->assertApiError(409, fn () => $this->stock->reserve($this->item(3)), 'INSUFFICIENT_STOCK');
        $this->assertSame([2, 0], $this->balance());
        $this->assertSame(0, StockReservation::query()->count());
    }

    public function test_reserve_is_idempotent_per_order_item(): void
    {
        $this->stock->receive($this->product, $this->main, 5);
        $item = $this->item(2);

        $first = $this->stock->reserve($item);
        $second = $this->stock->reserve($item);

        $this->assertSame($first->id, $second->id);
        $this->assertSame([5, 2], $this->balance());
        $this->assertSame(1, StockMovement::query()->where('movement_type', Type::Reservation)->count());
    }

    public function test_release_after_commit_is_rejected_and_commit_twice_deducts_once(): void
    {
        $this->stock->receive($this->product, $this->main, 5);
        $reservation = $this->stock->reserve($this->item(2));

        $this->stock->commit($reservation);
        $this->stock->commit($reservation);
        $this->assertSame([3, 0], $this->balance());

        $this->assertApiError(409, fn () => $this->stock->release($reservation));
        $this->assertSame([3, 0], $this->balance());
    }

    public function test_release_frees_stock_once_and_commit_after_release_is_rejected(): void
    {
        $this->stock->receive($this->product, $this->main, 5);
        $reservation = $this->stock->reserve($this->item(2));

        $this->stock->release($reservation);
        $this->stock->release($reservation);
        $this->assertSame([5, 0], $this->balance());

        $this->assertApiError(409, fn () => $this->stock->commit($reservation));
    }

    public function test_reservation_picks_the_first_active_warehouse_by_priority_with_enough_stock(): void
    {
        $second = Warehouse::factory()->create(['priority' => 2, 'is_active' => true]);
        $inactive = Warehouse::factory()->create(['priority' => 0, 'is_active' => false]);

        $this->stock->receive($this->product, $inactive, 100);
        $this->stock->receive($this->product, $this->main, 1);
        $this->stock->receive($this->product, $second, 5);

        // main has only 1: the whole quantity goes to the next warehouse, never split.
        $reservation = $this->stock->reserve($this->item(3));
        $this->assertSame($second->id, $reservation->warehouse_id);

        // Available over active warehouses only: main 1 + second (5 − 3); the inactive 100 do not count.
        $this->assertSame(3, $this->stock->available($this->product));
    }

    public function test_adjust_needs_a_reason_and_cannot_go_below_reserved(): void
    {
        $this->stock->receive($this->product, $this->main, 5);
        $this->stock->reserve($this->item(4));

        $this->assertApiError(422, fn () => $this->stock->adjust($this->product, $this->main, -1, '  '));
        $this->assertApiError(422, fn () => $this->stock->adjust($this->product, $this->main, 0, 'count'));
        $this->assertApiError(409, fn () => $this->stock->adjust($this->product, $this->main, -2, 'damaged'));

        $movement = $this->stock->adjust($this->product, $this->main, -1, 'damaged');
        $this->assertSame(Type::AdjustmentOut, $movement->movement_type);
        $this->assertSame('damaged', $movement->note);
        $this->assertSame([4, 4], $this->balance());
    }

    public function test_idempotency_key_runs_an_operation_once(): void
    {
        $first = $this->stock->receive($this->product, $this->main, 5, idempotencyKey: 'grn-1');
        $again = $this->stock->receive($this->product, $this->main, 5, idempotencyKey: 'grn-1');

        $this->assertSame($first->id, $again->id);
        $this->assertSame([5, 0], $this->balance());

        // The same key for a different operation is a client error, not a silent no-op.
        $this->assertApiError(409, fn () => $this->stock->receive($this->product, $this->main, 6, idempotencyKey: 'grn-1'), 'DUPLICATE_REQUEST');
    }

    public function test_refused_shipment_restock(): void
    {
        $this->stock->receive($this->product, $this->main, 5);
        $reservation = $this->stock->reserve($this->item(2));
        $this->stock->commit($reservation);

        $this->stock->restock($this->product, $this->main, 2, Type::RefusedReturn, 'order_item', $reservation->order_item_id, 'inspected', 'refused-1');
        $this->stock->restock($this->product, $this->main, 2, Type::RefusedReturn, 'order_item', $reservation->order_item_id, 'inspected', 'refused-1');

        $this->assertSame([5, 0], $this->balance());
    }

    public function test_movements_reconcile_with_balances(): void
    {
        $other = Warehouse::factory()->create(['priority' => 5]);
        $this->stock->receive($this->product, $this->main, 10);
        $this->stock->receive($this->product, $other, 4);
        $a = $this->stock->reserve($this->item(3));
        $b = $this->stock->reserve($this->item(2));
        $this->stock->commit($a);
        $this->stock->release($b);
        $this->stock->adjust($this->product, $other, -1, 'count');
        $this->stock->adjust($this->product, $this->main, 2, 'found');
        $c = $this->stock->reserve($this->item(4));
        $this->stock->restock($this->product, $this->main, 1, Type::ReturnRestock, 'return', 1);

        $signs = [
            'stock_in' => [1, 0], 'adjustment_in' => [1, 0], 'adjustment_out' => [-1, 0],
            'reservation' => [0, 1], 'reservation_release' => [0, -1], 'shipment_deduction' => [-1, -1],
            'refused_return' => [1, 0], 'return_restock' => [1, 0],
        ];

        foreach (DB::table('product_stock')->get() as $row) {
            $onHand = 0;
            $reserved = 0;
            $movements = StockMovement::query()->where('product_id', $row->product_id)->where('warehouse_id', $row->warehouse_id)->orderBy('id')->get();
            foreach ($movements as $m) {
                [$h, $r] = $signs[$m->movement_type->value];
                $onHand += $h * $m->quantity;
                $reserved += $r * $m->quantity;
                // Each row carries the running balance after it.
                $this->assertSame([$onHand, $reserved], [$m->on_hand_after, $m->reserved_after]);
            }
            $this->assertSame([$onHand, $reserved], [(int) $row->quantity_on_hand, (int) $row->quantity_reserved]);
        }

        $this->assertNotNull($c);
    }

    public function test_database_check_blocks_negative_stock_even_outside_the_service(): void
    {
        $this->stock->receive($this->product, $this->main, 1);

        $this->expectException(QueryException::class);
        DB::table('product_stock')->where('product_id', $this->product->id)->update(['quantity_on_hand' => -1]);
    }
}
