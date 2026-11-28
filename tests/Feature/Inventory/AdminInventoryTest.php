<?php

namespace Tests\Feature\Inventory;

use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Modules\Catalog\Models\Product;
use Modules\Inventory\Events\StockAdjusted;
use Modules\Inventory\Events\StockLow;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Models\OrderItem;
use Tests\Feature\Auth\AuthTestCase;

/** P10 batch 3: admin inventory API (balances, movements, receipts and adjustments) and events. */
class AdminInventoryTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private Product $product;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->product = Product::factory()->create(['sku' => 'KT-1']);
        $this->warehouse = Warehouse::factory()->create(['priority' => 1, 'code' => 'MAIN']);
    }

    private function staff(string $role = 'warehouse_staff'): static
    {
        return $this->actingAsStaff($this->userWithRoles([$role]));
    }

    /** @param  array<string, mixed>  $body */
    private function adjust(array $body, string $key = 'key-0000000000000001'): TestResponse
    {
        return $this->postJson('/api/v1/admin/inventory/adjustments', array_merge([
            'product_id' => $this->product->public_id,
            'warehouse_id' => $this->warehouse->id,
        ], $body), self::ORIGIN + ['Idempotency-Key' => $key]);
    }

    public function test_stock_in_then_adjustment_and_balances(): void
    {
        $this->staff()->adjust(['type' => 'stock_in', 'quantity' => 10])->assertCreated()->assertJsonPath('data.on_hand_after', 10);
        $this->adjust(['type' => 'adjustment', 'quantity' => -2, 'reason' => 'damaged'], 'key-0000000000000002')
            ->assertCreated()->assertJsonPath('data.type', 'adjustment_out')->assertJsonPath('data.on_hand_after', 8);

        $this->getJson('/api/v1/admin/inventory', self::ORIGIN)->assertOk()
            ->assertJsonPath('data.0.sku', 'KT-1')
            ->assertJsonPath('data.0.on_hand', 8)
            ->assertJsonPath('data.0.available', 8);

        $this->getJson('/api/v1/admin/inventory/movements?type=adjustment_out', self::ORIGIN)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.note', 'damaged');
        $this->assertDatabaseHas('audit_logs', ['action' => 'inventory.adjustment_out']);
    }

    public function test_adjustment_without_reason_is_rejected(): void
    {
        $this->staff()->adjust(['type' => 'adjustment', 'quantity' => 3])->assertUnprocessable()->assertJsonValidationErrors('reason', 'errors');
        $this->adjust(['type' => 'adjustment', 'quantity' => 3, 'reason' => '   '])->assertUnprocessable();
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_idempotency_key_is_required_and_replays_the_first_result(): void
    {
        $this->staff();
        $this->postJson('/api/v1/admin/inventory/adjustments', [
            'type' => 'stock_in', 'product_id' => $this->product->public_id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 5,
        ], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key', 'errors');

        $first = $this->adjust(['type' => 'stock_in', 'quantity' => 5])->assertCreated()->json('data.id');
        $this->adjust(['type' => 'stock_in', 'quantity' => 5])->assertOk()->assertJsonPath('data.id', $first);
        $this->adjust(['type' => 'stock_in', 'quantity' => 7])->assertConflict()->assertJsonPath('code', 'DUPLICATE_REQUEST');

        $this->assertSame(1, StockMovement::query()->count());
    }

    public function test_finance_staff_cannot_adjust_stock(): void
    {
        $this->staff('finance_staff')->adjust(['type' => 'adjustment', 'quantity' => 5, 'reason' => 'x'])
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->getJson('/api/v1/admin/inventory', self::ORIGIN)->assertForbidden();
    }

    public function test_orders_officer_can_view_but_not_adjust(): void
    {
        $this->staff('orders_officer');
        $this->getJson('/api/v1/admin/inventory', self::ORIGIN)->assertOk();
        $this->adjust(['type' => 'stock_in', 'quantity' => 1])->assertForbidden();
    }

    public function test_stock_adjusted_event_once_per_adjustment(): void
    {
        Event::fake([StockAdjusted::class]);

        $this->staff()->adjust(['type' => 'adjustment', 'quantity' => 4, 'reason' => 'count'])->assertCreated();
        $this->adjust(['type' => 'adjustment', 'quantity' => 4, 'reason' => 'count'])->assertOk(); // replay

        Event::assertDispatchedTimes(StockAdjusted::class, 1);
    }

    public function test_stock_low_when_available_crosses_the_reorder_level(): void
    {
        Event::fake([StockLow::class]);
        $stock = app(StockService::class);
        $stock->receive($this->product, $this->warehouse, 10);

        $this->staff()->putJson('/api/v1/admin/inventory/reorder-levels', [
            'product_id' => $this->product->public_id, 'warehouse_id' => $this->warehouse->id, 'reorder_level' => 3,
        ], self::ORIGIN)->assertOk();

        $item = fn (int $q) => OrderItem::factory()->create(['product_id' => $this->product->id, 'quantity' => $q, 'unit_price' => '100.00', 'line_total' => number_format(100 * $q, 2, '.', '')]);

        $stock->reserve($item(5)); // 10 → 5 available: above the level
        Event::assertNotDispatched(StockLow::class);

        $stock->reserve($item(2)); // 5 → 3: crosses the level
        $stock->reserve($item(1)); // 3 → 2: already low, no second alert

        Event::assertDispatchedTimes(StockLow::class, 1);
        Event::assertDispatched(StockLow::class, fn (StockLow $e) => $e->available === 3 && $e->reorderLevel === 3);

        $this->getJson('/api/v1/admin/inventory?low_stock=1', self::ORIGIN)->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_low', true);
    }

    public function test_no_stock_low_without_a_reorder_level(): void
    {
        Event::fake([StockLow::class]);
        $stock = app(StockService::class);
        $stock->receive($this->product, $this->warehouse, 2);
        $stock->adjust($this->product, $this->warehouse, -2, 'count');

        Event::assertNotDispatched(StockLow::class);
    }
}
