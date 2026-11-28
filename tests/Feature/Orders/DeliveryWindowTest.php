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
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Events\OrderCancelled;
use Modules\Orders\Events\OrderDelivered;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\CheckoutService;
use Modules\Orders\Services\OrderStateMachine;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Services\DeliveryFeeService;
use Modules\Users\Models\Address;
use Tests\Feature\Auth\AuthTestCase;

/** P15 batch 2: the return window is fixed at delivery (D-108); OrderDelivered and OrderCancelled. */
class DeliveryWindowTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private User $admin;

    private User $customer;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRoles(['system_admin']);
        $this->customer = $this->customer(['preferred_currency' => 'YER']);
        $this->product = Product::factory()->create(['status' => ProductStatus::Active, 'category_id' => Category::factory()->create()->id]);
        ProductTranslation::factory()->create(['product_id' => $this->product->id, 'locale' => 'ar', 'name' => 'قدر']);

        $this->actingAs($this->admin);
        app(PricingService::class)->setPrice($this->product, 'YER', '10000');
        app(StockService::class)->receive($this->product, Warehouse::factory()->create(['priority' => 1, 'is_active' => true]), 20);
        $this->app['auth']->forgetGuards();
    }

    private function order(): Order
    {
        $zone = DeliveryZone::factory()->create(['is_active' => true]);
        $this->actingAs($this->admin);
        app(DeliveryFeeService::class)->setFee($zone, 'YER', '1000', null, $this->admin);
        $this->app['auth']->forgetGuards();

        $cart = DB::table('carts')->where('user_id', $this->customer->id)->value('id')
            ?? DB::table('carts')->insertGetId(['user_id' => $this->customer->id, 'currency' => 'YER', 'created_at' => now()]);
        DB::table('cart_items')->insert(['cart_id' => $cart, 'product_id' => $this->product->id, 'quantity' => 1, 'created_at' => now()]);
        $address = Address::factory()->create(['user_id' => $this->customer->id, 'delivery_zone_id' => $zone->id, 'is_active' => true]);

        return app(CheckoutService::class)->place($this->customer, $address->load('deliveryZone'), OrderPaymentMethod::Cod, 'YER', 'k-'.uniqid('', true), null, null)['order'];
    }

    private function deliver(Order $order): Order
    {
        foreach ([OrderStatus::Preparing, OrderStatus::Shipped] as $to) {
            app(OrderStateMachine::class)->transition($order, $to, $this->admin);
        }
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cod-collection", ['amount' => '11000'], self::ORIGIN + ['Idempotency-Key' => 'window-'.uniqid('', true)])->assertOk();
        $this->app['auth']->forgetGuards();

        return $order->refresh();
    }

    private function setDays(?int $days): void
    {
        DB::table('store_settings')->where('setting_key', 'commissions.return_period_days')->update(['value' => json_encode($days)]);
    }

    public function test_delivery_fixes_the_window_and_later_setting_changes_do_not_move_it(): void
    {
        Event::fake([OrderDelivered::class]);
        $first = $this->deliver($this->order());

        $this->assertNotNull($first->delivered_at);
        $this->assertSame($first->delivered_at->copy()->addDays(7)->toIso8601String(), $first->return_window_ends_at?->toIso8601String());
        $this->assertNull($first->return_window_closed_at);
        Event::assertDispatchedTimes(OrderDelivered::class, 1);

        $this->setDays(14);
        $second = $this->deliver($this->order());

        $this->assertSame($first->delivered_at->copy()->addDays(7)->toIso8601String(), $first->refresh()->return_window_ends_at?->toIso8601String(), 'D-108: unchanged');
        $this->assertSame($second->delivered_at?->copy()->addDays(14)->toIso8601String(), $second->return_window_ends_at?->toIso8601String());

        $this->bearer($this->customer)->getJson("/api/v1/orders/{$second->public_id}")->assertOk()
            ->assertJsonPath('data.return_window_ends_at', $second->return_window_ends_at?->toIso8601String());
    }

    public function test_unset_period_means_no_window(): void
    {
        $this->setDays(null);
        $order = $this->deliver($this->order());

        $this->assertSame($order->delivered_at?->toIso8601String(), $order->return_window_ends_at?->toIso8601String());
    }

    public function test_cancellation_is_announced_with_its_reason(): void
    {
        Event::fake([OrderCancelled::class, OrderDelivered::class]);
        $order = $this->order();
        $this->bearer($this->customer)->postJson("/api/v1/orders/{$order->public_id}/cancel", ['reason' => 'غيّرت رأيي'])->assertOk();

        Event::assertDispatched(OrderCancelled::class, fn (OrderCancelled $e) => $e->order->id === $order->id && $e->reason === 'غيّرت رأيي');
        Event::assertNotDispatched(OrderDelivered::class);
        $this->assertNull($order->refresh()->delivered_at);
    }
}
