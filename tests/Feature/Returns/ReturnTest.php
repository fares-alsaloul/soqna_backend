<?php

namespace Tests\Feature\Returns;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\PricingService;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\CheckoutService;
use Modules\Orders\Services\OrderStateMachine;
use Modules\Returns\Events\OrderItemReturned;
use Modules\Returns\Events\ReturnWindowClosed;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Services\DeliveryFeeService;
use Modules\Users\Models\Address;
use Tests\Feature\Auth\AuthTestCase;

/** P15 batch 3: returns by line and quantity (D-30, D-68, D-109 to D-112; prompt test 13, operational part). */
class ReturnTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private User $admin;

    private User $customer;

    private Product $pot;

    private Product $pan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRoles(['system_admin']);
        $this->customer = $this->customer(['preferred_currency' => 'YER']);
        $warehouse = Warehouse::factory()->create(['priority' => 1, 'is_active' => true]);
        $this->actingAs($this->admin);
        foreach (['pot' => '10000', 'pan' => '5000'] as $name => $price) {
            $p = Product::factory()->create(['status' => ProductStatus::Active, 'category_id' => Category::factory()->create()->id]);
            ProductTranslation::factory()->create(['product_id' => $p->id, 'locale' => 'ar', 'name' => $name]);
            app(PricingService::class)->setPrice($p, 'YER', $price);
            app(StockService::class)->receive($p, $warehouse, 10);
            $this->{$name} = $p;
        }
        $this->app['auth']->forgetGuards();
    }

    /** A delivered COD order: 3 pots and 1 pan, delivery 1000, total 36000. */
    private function delivered(): Order
    {
        $zone = DeliveryZone::factory()->create(['is_active' => true]);
        $this->actingAs($this->admin);
        app(DeliveryFeeService::class)->setFee($zone, 'YER', '1000', null, $this->admin);
        $this->app['auth']->forgetGuards();

        $cart = DB::table('carts')->where('user_id', $this->customer->id)->value('id')
            ?? DB::table('carts')->insertGetId(['user_id' => $this->customer->id, 'currency' => 'YER', 'created_at' => now()]);
        DB::table('cart_items')->insert([
            ['cart_id' => $cart, 'product_id' => $this->pot->id, 'quantity' => 3, 'created_at' => now()],
            ['cart_id' => $cart, 'product_id' => $this->pan->id, 'quantity' => 1, 'created_at' => now()],
        ]);
        $address = Address::factory()->create(['user_id' => $this->customer->id, 'delivery_zone_id' => $zone->id, 'is_active' => true]);
        $order = app(CheckoutService::class)->place($this->customer, $address->load('deliveryZone'), OrderPaymentMethod::Cod, 'YER', 'k-'.uniqid('', true), null, null)['order'];

        foreach ([OrderStatus::Preparing, OrderStatus::Shipped] as $to) {
            app(OrderStateMachine::class)->transition($order, $to, $this->admin);
        }
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cod-collection", ['amount' => '36000'], self::ORIGIN + ['Idempotency-Key' => 'ret-'.uniqid('', true)])->assertOk();
        $this->app['auth']->forgetGuards();

        return $order->refresh();
    }

    private function item(Order $order, Product $product): int
    {
        return (int) DB::table('order_items')->where('order_id', $order->id)->where('product_id', $product->id)->value('id');
    }

    /**
     * @param  array<int, int>  $lines  item id => quantity
     * @param  array<string, mixed>  $extra
     */
    private function open(Order $order, array $lines, string $reason = 'defect', array $extra = []): TestResponse
    {
        $items = [];
        foreach ($lines as $id => $quantity) {
            $items[] = ['item_id' => $id, 'quantity' => $quantity];
        }

        return $this->postJson('/api/v1/admin/returns', array_merge(['order_id' => $order->public_id, 'reason_type' => $reason, 'items' => $items], $extra), self::ORIGIN);
    }

    private function onHand(Product $product): int
    {
        return (int) DB::table('product_stock')->where('product_id', $product->id)->value('quantity_on_hand');
    }

    private function asSupport(): void
    {
        $this->actingAsStaff($this->userWithRoles(['customer_service']));
    }

    public function test_prompt_13_partial_return_restocks_sound_units_and_prices_from_the_snapshot(): void
    {
        Event::fake([OrderItemReturned::class]);
        $order = $this->delivered();
        $pot = $this->item($order, $this->pot);
        $this->actingAs($this->admin);
        $this->travel(1)->seconds();
        app(PricingService::class)->setPrice($this->pot, 'YER', '99000'); // later price change: the snapshot rules
        $this->app['auth']->forgetGuards();
        $this->asSupport();

        $id = $this->open($order, [$pot => 2], 'defect', ['notes' => 'عبر واتساب'])->assertCreated()
            ->assertJsonPath('data.status', 'requested')->assertJsonPath('data.cost_bearer', 'store')
            ->assertJsonPath('data.items.0.quantity', 2)->json('data.id');
        $this->assertDatabaseHas('disputes', ['order_id' => $order->id, 'order_item_id' => $pot, 'dispute_type' => 'return', 'status' => 'open']);

        $this->postJson("/api/v1/admin/returns/{$id}/receive", [], self::ORIGIN)->assertConflict(); // not approved yet
        $this->postJson("/api/v1/admin/returns/{$id}/decision", ['decision' => 'approve'], self::ORIGIN)->assertOk()->assertJsonPath('data.status', 'approved');

        $before = $this->onHand($this->pot);
        $this->postJson("/api/v1/admin/returns/{$id}/receive", ['items' => [['item_id' => $pot, 'sound_quantity' => 1, 'condition_note' => 'كسر']]], self::ORIGIN)->assertOk()
            ->assertJsonPath('data.status', 'received')
            ->assertJsonPath('data.refund_amount', ['amount' => '20000.00', 'currency' => 'YER']) // partial: goods only (D-109)
            ->assertJsonPath('data.items.0.condition_note', 'كسر | damaged x1');

        $this->assertSame($before + 1, $this->onHand($this->pot), 'D-111: only the sound unit back');
        $this->assertDatabaseHas('stock_movements', ['product_id' => $this->pot->id, 'movement_type' => 'return_restock', 'quantity' => 1]);
        $this->assertSame(2, (int) DB::table('order_items')->where('id', $pot)->value('returned_quantity'));
        Event::assertDispatched(OrderItemReturned::class, fn (OrderItemReturned $e) => $e->item->id === $pot && $e->quantity === 2 && $e->amount === '20000.00');
        Event::assertDispatchedTimes(OrderItemReturned::class, 1);

        $this->postJson("/api/v1/admin/returns/{$id}/receive", [], self::ORIGIN)->assertConflict(); // once
        $this->assertDatabaseHas('audit_logs', ['action' => 'returns.received']);
    }

    public function test_quantity_cannot_exceed_what_is_left_and_the_window_is_enforced(): void
    {
        $order = $this->delivered();
        $pot = $this->item($order, $this->pot);
        $this->asSupport();

        $this->open($order, [$pot => 4])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->open($order, [999999 => 1])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->open($order, [$pot => 2])->assertCreated();
        $this->open($order, [$pot => 2])->assertUnprocessable(); // only 1 left while the first is open
        $this->open($order, [$pot => 1])->assertCreated();

        $this->travel(8)->days();
        $this->open($order, [$this->item($order, $this->pan) => 1])->assertConflict()->assertJsonPath('code', 'CONFLICT_STATE');
    }

    public function test_rejection_needs_a_reason_closes_the_dispute_and_frees_the_quantity(): void
    {
        $order = $this->delivered();
        $pot = $this->item($order, $this->pot);
        $this->asSupport();
        $id = $this->open($order, [$pot => 3], 'change_of_mind')->assertJsonPath('data.cost_bearer', 'customer')->json('data.id');

        $this->postJson("/api/v1/admin/returns/{$id}/decision", ['decision' => 'reject'], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/admin/returns/{$id}/decision", ['decision' => 'reject', 'reason' => 'المنتج مستخدم'], self::ORIGIN)->assertOk()
            ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.rejection_reason', 'المنتج مستخدم');
        $this->assertDatabaseHas('disputes', ['order_item_id' => $pot, 'dispute_type' => 'return', 'status' => 'closed']);
        $this->postJson("/api/v1/admin/returns/{$id}/decision", ['decision' => 'approve'], self::ORIGIN)->assertConflict();

        $this->open($order, [$pot => 3])->assertCreated(); // the quantity is free again
    }

    public function test_full_return_for_the_store_fault_refunds_delivery_too(): void
    {
        $order = $this->delivered();
        $this->asSupport();
        $id = $this->open($order, [$this->item($order, $this->pot) => 3, $this->item($order, $this->pan) => 1], 'wrong_item')->json('data.id');
        $this->postJson("/api/v1/admin/returns/{$id}/decision", ['decision' => 'approve'], self::ORIGIN)->assertOk();

        $this->postJson("/api/v1/admin/returns/{$id}/receive", [], self::ORIGIN)->assertOk()
            ->assertJsonPath('data.refund_amount', ['amount' => '36000.00', 'currency' => 'YER']); // 35000 goods + 1000 delivery (D-109)
    }

    public function test_full_return_by_change_of_mind_keeps_the_delivery_fee(): void
    {
        $order = $this->delivered();
        $this->asSupport();
        $id = $this->open($order, [$this->item($order, $this->pot) => 3, $this->item($order, $this->pan) => 1], 'change_of_mind')->json('data.id');
        $this->postJson("/api/v1/admin/returns/{$id}/decision", ['decision' => 'approve'], self::ORIGIN)->assertOk();

        $this->postJson("/api/v1/admin/returns/{$id}/receive", [], self::ORIGIN)->assertOk()
            ->assertJsonPath('data.refund_amount', ['amount' => '35000.00', 'currency' => 'YER']);
    }

    public function test_other_reason_needs_a_cost_bearer_and_only_delivered_orders_return(): void
    {
        $order = $this->delivered();
        $pot = $this->item($order, $this->pot);
        $this->asSupport();

        $this->open($order, [$pot => 1], 'other')->assertUnprocessable()->assertJsonValidationErrors('cost_bearer');
        $this->open($order, [$pot => 1], 'other', ['cost_bearer' => 'store'])->assertCreated()->assertJsonPath('data.cost_bearer', 'store');

        $fresh = Order::query()->whereKeyNot($order->id)->first();
        $this->assertNull($fresh);
        $this->getJson("/api/v1/admin/returns?order_id={$order->public_id}", self::ORIGIN)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_only_returns_manage(): void
    {
        $order = $this->delivered();
        $pot = $this->item($order, $this->pot);

        foreach (['warehouse_staff', 'finance_staff', 'orders_officer'] as $role) {
            $this->actingAsStaff($this->userWithRoles([$role]));
            $this->open($order, [$pot => 1])->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->bearer($this->customer)->postJson('/api/v1/admin/returns', ['order_id' => $order->public_id])->assertForbidden();

        $this->actingAsStaff($this->userWithRoles(['store_admin']));
        $this->open($order, [$pot => 1])->assertCreated();
    }

    public function test_window_closed_is_announced_once_after_the_stored_window(): void
    {
        Event::fake([ReturnWindowClosed::class]);
        $order = $this->delivered();

        $this->travel(6)->days();
        $this->artisan('returns:close-windows')->expectsOutput('Closed return windows: 0');

        $this->travel(2)->days();
        $this->artisan('returns:close-windows')->expectsOutput('Closed return windows: 1')->assertSuccessful();
        $this->assertNotNull($order->refresh()->return_window_closed_at);
        Event::assertDispatched(ReturnWindowClosed::class, fn (ReturnWindowClosed $e) => $e->order->id === $order->id);

        $this->artisan('returns:close-windows')->expectsOutput('Closed return windows: 0'); // idempotent
        Event::assertDispatchedTimes(ReturnWindowClosed::class, 1);
    }

    public function test_open_or_unrefunded_returns_hold_the_window_until_they_close(): void
    {
        Event::fake([ReturnWindowClosed::class]);
        $order = $this->delivered();
        $pot = $this->item($order, $this->pot);
        $this->asSupport();
        $first = $this->open($order, [$pot => 1])->json('data.id');
        $second = $this->open($order, [$pot => 1])->json('data.id');
        $this->postJson("/api/v1/admin/returns/{$second}/decision", ['decision' => 'approve'], self::ORIGIN)->assertOk();
        $this->postJson("/api/v1/admin/returns/{$second}/receive", [], self::ORIGIN)->assertOk(); // received, refund pending

        $this->travel(8)->days();
        $this->artisan('returns:close-windows')->expectsOutput('Closed return windows: 0');

        $this->asSupport();
        $this->postJson("/api/v1/admin/returns/{$first}/decision", ['decision' => 'reject', 'reason' => 'خارج الشروط'], self::ORIGIN)->assertOk();
        $this->artisan('returns:close-windows')->expectsOutput('Closed return windows: 0'); // the received one still waits for its refund

        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $refund = (string) DB::table('refunds')->value('public_id');
        $this->post("/api/v1/admin/refunds/{$refund}/complete", ['reference_number' => 'CASH-9'], self::ORIGIN + ['Accept' => 'application/json'])->assertOk();
        $this->artisan('returns:close-windows')->expectsOutput('Closed return windows: 1');
        Event::assertDispatchedTimes(ReturnWindowClosed::class, 1);
    }
}
