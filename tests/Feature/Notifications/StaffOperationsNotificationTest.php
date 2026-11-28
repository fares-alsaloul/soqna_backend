<?php

namespace Tests\Feature\Notifications;

use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Notifications\Models\UserNotification;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Events\OrderCancelled;
use Modules\Orders\Events\OrderPlaced;
use Modules\Orders\Events\OrderStatusChanged;
use Modules\Orders\Models\Order;
use Tests\Feature\Auth\AuthTestCase;

/** D-167: the admin panel's bell. Each notice goes to the staff of that work, and to system admins. */
class StaffOperationsNotificationTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    public function test_a_new_order_reaches_order_staff_and_admins_only(): void
    {
        $officer = $this->userWithRoles(['orders_officer']);
        $admin = $this->userWithRoles(['system_admin']);
        $warehouse = $this->userWithRoles(['warehouse_staff']);
        $order = Order::factory()->create();

        OrderPlaced::dispatch($order);
        OrderPlaced::dispatch($order); // the same event twice notifies once

        foreach ([$officer, $admin] as $u) {
            $this->assertSame(1, UserNotification::query()->where('user_id', $u->id)->where('type', 'staff_order_placed')->count());
        }
        $this->assertSame(0, UserNotification::query()->where('user_id', $warehouse->id)->count());

        // The panel reads it in its language, with a link to the order.
        $this->actingAsStaff($officer)->getJson('/api/v1/notifications', self::ORIGIN + ['Accept-Language' => 'ar'])->assertOk()
            ->assertJsonPath('data.0.type', 'staff_order_placed')
            ->assertJsonPath('data.0.title', 'طلب جديد')
            ->assertJsonPath('data.0.link.screen', 'admin_order')->assertJsonPath('data.0.link.id', $order->public_id);
        $this->getJson('/api/v1/notifications/unread-count', self::ORIGIN)->assertOk()->assertJsonPath('data.unread', 1);
    }

    /** An admin who is also the buyer gets both notices: the staff one is not taken for the customer one. */
    public function test_a_staff_member_who_is_the_buyer_still_gets_the_staff_notice(): void
    {
        $admin = $this->userWithRoles(['system_admin']);
        $order = Order::factory()->create(['user_id' => $admin->id]);

        OrderPlaced::dispatch($order);

        $types = UserNotification::query()->where('user_id', $admin->id)->pluck('type')->sort()->values()->all();
        $this->assertContains('staff_order_placed', $types);
        $this->assertContains('order_placed', $types);
    }

    public function test_only_a_customer_cancellation_and_a_refused_delivery_are_told(): void
    {
        $officer = $this->userWithRoles(['orders_officer']);
        $byCustomer = Order::factory()->create();
        $byCustomer->forceFill(['status' => OrderStatus::Cancelled, 'cancelled_by' => $byCustomer->user_id, 'cancelled_at' => now()])->save();
        $byStaff = Order::factory()->create();
        $byStaff->forceFill(['status' => OrderStatus::Cancelled, 'cancelled_by' => $officer->id, 'cancelled_at' => now()])->save();

        OrderCancelled::dispatch($byCustomer, 'غيرت رأيي');
        OrderCancelled::dispatch($byStaff, null);
        OrderStatusChanged::dispatch($byStaff, 'shipped', 'delivery_refused');
        OrderStatusChanged::dispatch($byStaff, 'confirmed', 'preparing');

        $types = UserNotification::query()->where('user_id', $officer->id)->pluck('type')->sort()->values()->all();
        $this->assertSame(['staff_delivery_refused', 'staff_order_cancelled'], $types);
    }

    public function test_running_out_of_stock_tells_the_warehouse(): void
    {
        $keeper = $this->userWithRoles(['warehouse_staff']);
        $admin = $this->userWithRoles(['system_admin']);
        $warehouse = Warehouse::factory()->create(['is_active' => true]);
        $product = Product::factory()->create();
        ProductTranslation::factory()->create(['product_id' => $product->id, 'locale' => 'ar', 'name' => 'قدر']);
        $this->actingAs($admin);
        app(StockService::class)->receive($product, $warehouse, 2);
        $this->assertSame(0, UserNotification::query()->where('type', 'staff_stock_out')->count());

        app(StockService::class)->adjust($product, $warehouse, -2, 'جرد', 'adjust-key-0000000001');

        $n = UserNotification::query()->where('user_id', $keeper->id)->where('type', 'staff_stock_out')->firstOrFail();
        $this->assertSame('قدر', $n->data['params']['product']);
        $this->assertEquals(['screen' => 'admin_product', 'id' => $product->public_id], $n->data['link']);
    }
}
