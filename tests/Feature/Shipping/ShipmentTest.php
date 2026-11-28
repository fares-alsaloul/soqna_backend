<?php

namespace Tests\Feature\Shipping;

use App\Models\User;
use Illuminate\Support\Facades\DB;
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
use Modules\Payments\Enums\PaymentStatus;
use Modules\Payments\Models\Payment;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Services\DeliveryFeeService;
use Modules\Users\Models\Address;
use Tests\Feature\Auth\AuthTestCase;

/** P15 batch 1: shipments follow the order, events, refused goods back to stock (D-01, D-64, D-111). */
class ShipmentTest extends AuthTestCase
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

    private function order(OrderPaymentMethod $method = OrderPaymentMethod::Cod): Order
    {
        $zone = DeliveryZone::factory()->create(['is_active' => true]);
        $this->actingAs($this->admin);
        app(DeliveryFeeService::class)->setFee($zone, 'YER', '1000', null, $this->admin);
        $this->app['auth']->forgetGuards();

        $cart = DB::table('carts')->where('user_id', $this->customer->id)->value('id')
            ?? DB::table('carts')->insertGetId(['user_id' => $this->customer->id, 'currency' => 'YER', 'created_at' => now()]);
        DB::table('cart_items')->insert(['cart_id' => $cart, 'product_id' => $this->product->id, 'quantity' => 2, 'created_at' => now()]);
        $address = Address::factory()->create(['user_id' => $this->customer->id, 'delivery_zone_id' => $zone->id, 'is_active' => true]);

        return app(CheckoutService::class)->place($this->customer, $address->load('deliveryZone'), $method, 'YER', 'k-'.uniqid('', true), null, null)['order'];
    }

    private function shipment(Order $order): Shipment
    {
        return Shipment::query()->where('order_id', $order->id)->firstOrFail();
    }

    /** @param  array<string, mixed>  $body */
    private function event(Order $order, array $body): TestResponse
    {
        return $this->postJson("/api/v1/admin/shipments/{$this->shipment($order)->id}/events", $body, self::ORIGIN);
    }

    /** @return array{0: int, 1: int} on hand, reserved */
    private function stock(): array
    {
        $row = DB::table('product_stock')->where('product_id', $this->product->id)->first();

        return [(int) $row->quantity_on_hand, (int) $row->quantity_reserved];
    }

    public function test_every_order_gets_a_pending_shipment_from_its_warehouse(): void
    {
        $order = $this->order();

        $shipment = $this->shipment($order);
        $this->assertSame([ShipmentStatus::Pending, $this->warehouse->id], [$shipment->status, $shipment->warehouse_id]);
        $this->assertDatabaseHas('shipment_events', ['shipment_id' => $shipment->id, 'event_type' => 'created']);
    }

    public function test_cod_lifecycle_through_shipment_events(): void
    {
        $order = $this->order();
        $staff = $this->userWithRoles(['warehouse_staff', 'orders_officer']);
        $this->actingAsStaff($staff);

        $this->event($order, ['type' => 'preparing'])->assertCreated()->assertJsonPath('data.status', 'preparing');
        $this->event($order, ['type' => 'tracking_updated', 'tracking_number' => 'SQ-TRK-1'])->assertCreated()->assertJsonPath('data.tracking_number', 'SQ-TRK-1');
        $this->event($order, ['type' => 'out_for_delivery'])->assertCreated()->assertJsonPath('data.status', 'out_for_delivery');
        $this->assertSame(OrderStatus::Shipped, $order->refresh()->status);
        $this->assertSame([8, 0], $this->stock(), 'D-64: deducted when the shipment leaves');
        $this->assertNotNull($this->shipment($order)->shipped_at);

        $this->event($order, ['type' => 'delivery_attempt_failed', 'note' => 'لا أحد في المنزل'])->assertCreated()->assertJsonPath('data.status', 'out_for_delivery');
        $this->event($order, ['type' => 'delivered'])->assertConflict(); // COD: delivered only by recording the collection (D-107)

        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cod-collection", ['amount' => '21000'], self::ORIGIN + ['Idempotency-Key' => 'ship-collect-0001'])->assertOk();
        $shipment = $this->shipment($order);
        $this->assertSame(ShipmentStatus::Delivered, $shipment->status);
        $this->assertNotNull($shipment->delivered_at);
        $this->assertSame(
            ['created', 'preparing', 'tracking_updated', 'out_for_delivery', 'delivery_attempt_failed', 'delivered'],
            DB::table('shipment_events')->where('shipment_id', $shipment->id)->orderBy('id')->pluck('event_type')->all(),
        );

        // The customer sees the steps and tracking, never staff notes.
        $this->app['auth']->forgetGuards();
        $body = $this->bearer($this->customer)->getJson("/api/v1/orders/{$order->public_id}")->assertOk()
            ->assertJsonPath('data.shipment.status', 'delivered')
            ->assertJsonPath('data.shipment.tracking_number', 'SQ-TRK-1')
            ->assertJsonPath('data.shipment.steps.*.status', ['created', 'preparing', 'out_for_delivery', 'delivered'])
            ->getContent();
        $this->assertStringNotContainsString('لا أحد في المنزل', (string) $body);
    }

    public function test_note_events_need_text_and_unknown_types_are_rejected(): void
    {
        $order = $this->order();
        $this->actingAsStaff($this->userWithRoles(['warehouse_staff']));

        $this->event($order, ['type' => 'note'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->event($order, ['type' => 'tracking_updated'])->assertUnprocessable()->assertJsonValidationErrors('tracking_number');
        $this->event($order, ['type' => 'teleported'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->event($order, ['type' => 'out_for_delivery'])->assertConflict(); // not prepared yet: the state machine decides
        $this->postJson('/api/v1/admin/shipments/999999/events', ['type' => 'note', 'note' => 'x'], self::ORIGIN)->assertNotFound();
    }

    public function test_refused_shipment_returns_only_sound_goods_to_stock(): void
    {
        $order = $this->order();
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->event($order, ['type' => 'preparing']);
        $this->event($order, ['type' => 'out_for_delivery']);
        $this->assertSame([8, 0], $this->stock());

        $this->event($order, ['type' => 'refused'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->event($order, ['type' => 'refused', 'note' => 'رفض العميل'])->assertCreated()->assertJsonPath('data.status', 'refused');
        $this->assertSame(OrderStatus::DeliveryRefused, $order->refresh()->status);
        $this->assertSame(PaymentStatus::Voided, Payment::query()->value('status'));

        $itemId = (int) DB::table('order_items')->where('order_id', $order->id)->value('id');
        $this->event($order, ['type' => 'returned_to_warehouse', 'items' => [['item_id' => $itemId, 'sound_quantity' => 3]]])->assertUnprocessable();
        $this->event($order, ['type' => 'returned_to_warehouse', 'items' => [['item_id' => 999999, 'sound_quantity' => 1]]])->assertUnprocessable();
        $this->event($order, ['type' => 'returned_to_warehouse', 'note' => 'فحص', 'items' => [['item_id' => $itemId, 'sound_quantity' => 1]]])
            ->assertCreated()->assertJsonPath('data.status', 'returned_to_warehouse');

        $this->assertSame([9, 0], $this->stock(), 'D-111: only the sound unit is back');
        $this->assertDatabaseHas('stock_movements', ['product_id' => $this->product->id, 'movement_type' => 'refused_return', 'quantity' => 1]);
        $this->assertStringContainsString('damaged', (string) DB::table('shipment_events')->where('event_type', 'returned_to_warehouse')->value('note'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'shipments.returned_to_warehouse']);

        $this->event($order, ['type' => 'returned_to_warehouse'])->assertConflict(); // once
        $this->assertSame([9, 0], $this->stock());
    }

    public function test_paid_wallet_transfer_order_is_delivered_through_the_shipment(): void
    {
        DB::table('payment_receiving_wallets')->insert(['id' => 1, 'wallet_type' => 'w', 'wallet_number' => '1', 'holder_name' => 'h', 'is_active' => true, 'sort_order' => 0, 'created_by' => $this->admin->id, 'created_at' => now()]);
        DB::table('payment_receiving_wallet_currencies')->insert(['wallet_id' => 1, 'currency' => 'YER']);
        $order = $this->order(OrderPaymentMethod::WalletTransfer);
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));

        // Not paid: cannot be prepared (pending_payment) nor delivered.
        $this->event($order, ['type' => 'preparing'])->assertConflict();

        Payment::query()->where('order_id', $order->id)->update(['status' => 'paid', 'paid_at' => now()]);
        DB::table('orders')->where('id', $order->id)->update(['status' => 'confirmed']);
        $this->event($order, ['type' => 'preparing'])->assertCreated();
        $this->event($order, ['type' => 'out_for_delivery'])->assertCreated();
        $this->event($order, ['type' => 'delivered'])->assertCreated()->assertJsonPath('data.status', 'delivered');
        $this->assertSame(OrderStatus::Delivered, $order->refresh()->status);
    }

    public function test_order_status_and_cancellation_keep_the_shipment_in_step(): void
    {
        $order = $this->order();
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/status", ['status' => 'preparing'], self::ORIGIN)->assertOk();
        $this->assertSame(ShipmentStatus::Preparing, $this->shipment($order)->status);

        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cancel", ['reason' => 'طلب العميل'], self::ORIGIN)->assertOk();
        $this->assertSame(ShipmentStatus::Cancelled, $this->shipment($order)->status);
        $this->assertDatabaseHas('shipment_events', ['event_type' => 'cancelled', 'note' => 'طلب العميل']);

        $this->getJson("/api/v1/admin/orders/{$order->public_id}", self::ORIGIN)->assertOk()
            ->assertJsonPath('data.shipment.status', 'cancelled')
            ->assertJsonPath('data.items.0.item_id', fn ($id) => is_int($id));
    }

    public function test_d01_only_the_store_touches_shipments(): void
    {
        $order = $this->order();

        $marketer = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $marketer->id, 'status' => ResellerApplicationStatus::Approved]);
        ResellerProfile::factory()->create(['user_id' => $marketer->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);
        $this->bearer($marketer)->postJson("/api/v1/admin/shipments/{$this->shipment($order)->id}/events", ['type' => 'preparing'])->assertForbidden();
        $this->bearer($marketer)->getJson('/api/v1/admin/shipments')->assertForbidden();
        $this->app['auth']->forgetGuards();

        foreach (['customer_service', 'finance_staff', 'products_manager'] as $role) {
            $this->actingAsStaff($this->userWithRoles([$role]));
            $this->event($order, ['type' => 'preparing'])->assertForbidden();
        }

        $this->actingAsStaff($this->userWithRoles(['warehouse_staff']));
        $this->getJson('/api/v1/admin/shipments?status=pending', self::ORIGIN)->assertOk()->assertJsonPath('data.0.order.id', $order->public_id);
        $this->assertSame(ShipmentStatus::Pending, $this->shipment($order)->status);
    }
}
