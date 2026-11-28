<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\PricingService;
use Modules\Inventory\Enums\StockReservationStatus;
use Modules\Inventory\Models\StockReservation;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Events\OrderStatusChanged;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\CheckoutService;
use Modules\Orders\Services\OrderStateMachine;
use Modules\Settings\Models\StoreSetting;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Services\DeliveryFeeService;
use Modules\Users\Models\Address;
use Tests\Feature\Auth\AuthTestCase;

/** P13 batch 3: OrderStateMachine and the status endpoints (prompt test 7 alternative, D-63, D-64, D-68). */
class OrderStatusTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private User $admin;

    private User $customer;

    private Product $product;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRoles(['system_admin']);
        $this->customer = $this->customer(['preferred_currency' => 'YER']);
        $this->warehouse = Warehouse::factory()->create(['priority' => 1, 'is_active' => true]);
        $this->product = Product::factory()->create(['status' => ProductStatus::Active, 'category_id' => Category::factory()->create()->id]);
        ProductTranslation::factory()->create(['product_id' => $this->product->id, 'locale' => 'ar', 'name' => 'قدر']);

        $this->actingAs($this->admin);
        app(PricingService::class)->setPrice($this->product, 'YER', '10000');
        app(StockService::class)->receive($this->product, $this->warehouse, 10);
        $this->app['auth']->forgetGuards();
    }

    private function order(?User $buyer = null, int $quantity = 2): Order
    {
        $buyer ??= $this->customer;
        $zone = DeliveryZone::factory()->create(['is_active' => true]);
        $this->actingAs($this->admin);
        app(DeliveryFeeService::class)->setFee($zone, 'YER', '1000', null, $this->admin);
        $this->app['auth']->forgetGuards();

        $cart = DB::table('carts')->where('user_id', $buyer->id)->value('id')
            ?? DB::table('carts')->insertGetId(['user_id' => $buyer->id, 'currency' => 'YER', 'created_at' => now()]);
        DB::table('cart_items')->insert(['cart_id' => $cart, 'product_id' => $this->product->id, 'quantity' => $quantity, 'created_at' => now()]);
        $address = Address::factory()->create(['user_id' => $buyer->id, 'delivery_zone_id' => $zone->id, 'is_active' => true]);

        return app(CheckoutService::class)->place($buyer, $address->load('deliveryZone'), OrderPaymentMethod::Cod, 'YER', 'k-'.uniqid('', true), null, null)['order'];
    }

    /** @return array{0: int, 1: int} on hand, reserved */
    private function stock(): array
    {
        $row = DB::table('product_stock')->where('product_id', $this->product->id)->first();

        return [(int) $row->quantity_on_hand, (int) $row->quantity_reserved];
    }

    public function test_full_cycle_records_history_and_moves_stock(): void
    {
        Event::fake([OrderStatusChanged::class]);
        $order = $this->order();
        $this->assertSame([10, 2], $this->stock());

        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/status", ['status' => 'preparing'], self::ORIGIN)->assertOk()->assertJsonPath('data.status', 'preparing');
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/status", ['status' => 'shipped'], self::ORIGIN)->assertOk();

        $this->assertSame([8, 0], $this->stock(), 'D-64: deducted when the shipment leaves');
        $this->assertSame(StockReservationStatus::Consumed, StockReservation::query()->value('status'));
        $this->assertSame(
            [[null, 'confirmed'], ['confirmed', 'preparing'], ['preparing', 'shipped']],
            DB::table('order_status_history')->where('order_id', $order->id)->orderBy('id')->get()->map(fn ($r) => [$r->from_status, $r->to_status])->all(),
        );
        Event::assertDispatchedTimes(OrderStatusChanged::class, 2);
        $this->assertDatabaseHas('audit_logs', ['action' => 'orders.status_changed']);
    }

    public function test_transitions_not_in_the_state_machine_are_rejected(): void
    {
        $order = $this->order();
        $machine = app(OrderStateMachine::class);

        foreach ([OrderStatus::Shipped, OrderStatus::Delivered, OrderStatus::DeliveryRefused, OrderStatus::PendingPayment] as $to) {
            $this->assertFalse($machine->canTransition($order, $to), "confirmed → {$to->value}");
        }

        $this->actingAsStaff($this->admin);
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/status", ['status' => 'delivered'], self::ORIGIN)->assertUnprocessable();
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/status", ['status' => 'shipped'], self::ORIGIN)->assertConflict();
        $this->assertSame(OrderStatus::Confirmed, $order->refresh()->status);
    }

    public function test_customer_cancels_before_preparing_and_stock_is_released(): void
    {
        $order = $this->order();

        $this->bearer($this->customer)->postJson("/api/v1/orders/{$order->public_id}/cancel", ['reason' => 'غيرت رأيي'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.can_cancel', false);

        $this->assertSame([10, 0], $this->stock());
        $this->assertSame(StockReservationStatus::Released, StockReservation::query()->value('status'));
        $order->refresh();
        $this->assertSame([$this->customer->id, 'غيرت رأيي'], [$order->cancelled_by, $order->cancellation_reason]);

        $this->bearer($this->customer)->postJson("/api/v1/orders/{$order->public_id}/cancel")->assertConflict()->assertJsonPath('code', 'ORDER_NOT_CANCELLABLE');
    }

    public function test_customer_cannot_cancel_after_preparing_but_staff_can(): void
    {
        $order = $this->order();
        app(OrderStateMachine::class)->transition($order, OrderStatus::Preparing, $this->admin);

        $this->bearer($this->customer)->postJson("/api/v1/orders/{$order->public_id}/cancel")->assertConflict()->assertJsonPath('code', 'ORDER_NOT_CANCELLABLE');

        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cancel", [], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('reason', 'errors');
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cancel", ['reason' => 'نفاد'], self::ORIGIN)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame([10, 0], $this->stock());
    }

    public function test_customer_confirmation_step_when_enabled(): void
    {
        StoreSetting::query()->whereKey('orders.cod_confirmation_enabled')->update(['value' => json_encode(true)]);
        $order = $this->order();

        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/status", ['status' => 'preparing'], self::ORIGIN)->assertConflict();
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/customer-confirmation", [], self::ORIGIN)->assertOk()
            ->assertJsonPath('data.customer_confirmed_at', fn ($v) => $v !== null);
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/status", ['status' => 'preparing'], self::ORIGIN)->assertOk();
    }

    public function test_confirmation_step_is_off_while_the_setting_is_unset(): void
    {
        $order = $this->order();

        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/status", ['status' => 'preparing'], self::ORIGIN)->assertOk();
    }

    public function test_prompt_7_marketer_and_other_customers_cannot_change_an_order(): void
    {
        $order = $this->order();
        $marketer = $this->userWithRoles(['customer', 'reseller']);

        $this->bearer($marketer)->postJson("/api/v1/admin/orders/{$order->public_id}/status", ['status' => 'preparing'])->assertForbidden();
        $this->bearer($marketer)->postJson("/api/v1/admin/orders/{$order->public_id}/cancel", ['reason' => 'x'])->assertForbidden();
        $this->bearer($marketer)->postJson("/api/v1/orders/{$order->public_id}/cancel")->assertNotFound();
        $this->bearer($this->customer())->postJson("/api/v1/orders/{$order->public_id}/cancel")->assertNotFound();

        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/status", ['status' => 'preparing'], self::ORIGIN)->assertForbidden();

        $this->assertSame(OrderStatus::Confirmed, $order->refresh()->status);
    }
}
