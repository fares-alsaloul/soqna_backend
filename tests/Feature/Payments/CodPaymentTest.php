<?php

namespace Tests\Feature\Payments;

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
use Modules\Payments\Enums\PaymentStatus;
use Modules\Payments\Events\OrderPaid;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\PaymentReceivingWallet;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Services\DeliveryFeeService;
use Modules\Users\Models\Address;
use Tests\Feature\Auth\AuthTestCase;

/** P14 batch 1: the payment opened with the order, COD collection (D-53, D-107), refusal, voiding, customer views. */
class CodPaymentTest extends AuthTestCase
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
        app(StockService::class)->receive($this->product, Warehouse::factory()->create(['priority' => 1, 'is_active' => true]), 10);
        $this->app['auth']->forgetGuards();
    }

    private function order(OrderPaymentMethod $method = OrderPaymentMethod::Cod, ?User $buyer = null): Order
    {
        $buyer ??= $this->customer;
        $zone = DeliveryZone::factory()->create(['is_active' => true]);
        $this->actingAs($this->admin);
        app(DeliveryFeeService::class)->setFee($zone, 'YER', '1000', null, $this->admin);
        $this->app['auth']->forgetGuards();

        $cart = DB::table('carts')->where('user_id', $buyer->id)->value('id')
            ?? DB::table('carts')->insertGetId(['user_id' => $buyer->id, 'currency' => 'YER', 'created_at' => now()]);
        DB::table('cart_items')->insert(['cart_id' => $cart, 'product_id' => $this->product->id, 'quantity' => 2, 'created_at' => now()]);
        $address = Address::factory()->create(['user_id' => $buyer->id, 'delivery_zone_id' => $zone->id, 'is_active' => true]);

        return app(CheckoutService::class)->place($buyer, $address->load('deliveryZone'), $method, 'YER', 'k-'.uniqid('', true), null, null)['order'];
    }

    private function ship(Order $order): void
    {
        foreach ([OrderStatus::Preparing, OrderStatus::Shipped] as $to) {
            app(OrderStateMachine::class)->transition($order, $to, $this->admin);
        }
    }

    private function collect(Order $order, string $amount = '21000', string $key = 'collect-key-0001'): TestResponse
    {
        return $this->postJson("/api/v1/admin/orders/{$order->public_id}/cod-collection", ['amount' => $amount], self::ORIGIN + ['Idempotency-Key' => $key]);
    }

    public function test_every_order_opens_a_pending_payment_for_its_total(): void
    {
        $order = $this->order();

        $payment = Payment::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame([PaymentStatus::Pending, 'cod', '21000.00', 'YER'], [$payment->status, $payment->method->value, (string) $payment->amount, $payment->currency]);
        $this->assertDatabaseHas('payment_status_history', ['payment_id' => $payment->id, 'from_status' => null, 'to_status' => 'pending']);

        $this->bearer($this->customer)->getJson("/api/v1/orders/{$order->public_id}/payment")->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.amount', ['amount' => '21000.00', 'currency' => 'YER'])
            ->assertJsonMissingPath('data.collection');
        $this->bearer($this->customer())->getJson("/api/v1/orders/{$order->public_id}/payment")->assertNotFound();
    }

    public function test_cod_collection_pays_and_delivers_in_one_step(): void
    {
        Event::fake([OrderPaid::class]);
        $order = $this->order();
        $this->ship($order);
        $officer = $this->userWithRoles(['orders_officer']);

        $this->actingAsStaff($officer);
        $this->collect($order)->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.collection.amount', ['amount' => '21000.00', 'currency' => 'YER'])
            ->assertJsonPath('data.collection.collected_by.id', $officer->public_id);

        $this->assertSame(OrderStatus::Delivered, $order->refresh()->status, 'D-107');
        $payment = Payment::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame([PaymentStatus::Paid, $officer->id], [$payment->status, $payment->collected_by]);
        $this->assertNotNull($payment->paid_at);
        $this->assertDatabaseHas('payment_status_history', ['payment_id' => $payment->id, 'from_status' => 'pending', 'to_status' => 'paid', 'actor_id' => $officer->id]);
        $this->assertDatabaseHas('order_status_history', ['order_id' => $order->id, 'from_status' => 'shipped', 'to_status' => 'delivered']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payments.cod_collected']);
        Event::assertDispatchedTimes(OrderPaid::class, 1);

        // Same key, same amount: same result, no second event. Same key, other amount: DUPLICATE_REQUEST. New key: already paid.
        $this->collect($order)->assertOk()->assertJsonPath('data.status', 'paid');
        Event::assertDispatchedTimes(OrderPaid::class, 1);
        $this->collect($order, '20000')->assertConflict()->assertJsonPath('code', 'DUPLICATE_REQUEST');
        $this->collect($order, '21000', 'another-key-00001')->assertConflict()->assertJsonPath('code', 'PAYMENT_ALREADY_PAID');

        $this->getJson("/api/v1/admin/orders/{$order->public_id}", self::ORIGIN)->assertOk()->assertJsonPath('data.payment.status', 'paid');
    }

    public function test_collection_needs_a_shipped_cod_order_and_the_exact_total(): void
    {
        $order = $this->order();
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));

        $this->collect($order)->assertConflict()->assertJsonPath('code', 'CONFLICT_STATE'); // not shipped yet
        $this->ship($order);
        $this->collect($order, '20999')->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->collect($order, '21000.5')->assertUnprocessable()->assertJsonValidationErrors('amount'); // YER has no decimals
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cod-collection", ['amount' => '21000'], self::ORIGIN)
            ->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cod-collection", ['amount' => '21000', 'collected_at' => now()->addDay()->toIso8601String()], self::ORIGIN + ['Idempotency-Key' => 'collect-key-0002'])
            ->assertUnprocessable()->assertJsonValidationErrors('collected_at');

        $this->assertSame([PaymentStatus::Pending, OrderStatus::Shipped], [Payment::query()->value('status'), $order->refresh()->status]);
    }

    public function test_only_payments_collect_cod_may_record_collection(): void
    {
        $order = $this->order();
        $this->ship($order);

        foreach (['customer_service', 'finance_staff', 'warehouse_staff'] as $role) {
            $this->actingAsStaff($this->userWithRoles([$role]));
            $this->collect($order)->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->bearer($this->customer)->postJson("/api/v1/admin/orders/{$order->public_id}/cod-collection", ['amount' => '21000'], ['Idempotency-Key' => 'collect-key-0003'])->assertForbidden();
    }

    public function test_delivery_refusal_ends_the_order_and_voids_the_payment(): void
    {
        $order = $this->order();
        $this->ship($order);
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));

        $this->postJson("/api/v1/admin/orders/{$order->public_id}/delivery-refused", [], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/delivery-refused", ['reason' => 'رفض العميل الاستلام'], self::ORIGIN)
            ->assertOk()->assertJsonPath('data.status', 'delivery_refused');
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/delivery-refused", ['reason' => 'مكرر'], self::ORIGIN)
            ->assertOk()->assertJsonPath('data.status', 'delivery_refused');

        $this->assertSame(PaymentStatus::Voided, Payment::query()->value('status'));
        $this->assertSame(1, DB::table('order_status_history')->where('order_id', $order->id)->where('to_status', 'delivery_refused')->count());
        $this->collect($order)->assertConflict();
    }

    public function test_refusal_needs_a_shipped_order_and_orders_update_status(): void
    {
        $order = $this->order();
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/delivery-refused", ['reason' => 'x'], self::ORIGIN)->assertConflict();

        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/delivery-refused", ['reason' => 'x'], self::ORIGIN)->assertForbidden();
    }

    public function test_cancelling_voids_the_unpaid_payment(): void
    {
        $order = $this->order();
        $this->bearer($this->customer)->postJson("/api/v1/orders/{$order->public_id}/cancel")->assertOk();

        $this->assertSame(PaymentStatus::Voided, Payment::query()->value('status'));
        $this->assertDatabaseHas('payment_status_history', ['to_status' => 'voided', 'actor_id' => $this->customer->id]);
    }

    public function test_payment_methods_follow_active_wallets(): void
    {
        $this->bearer($this->customer)->getJson('/api/v1/payment-methods', ['Accept-Language' => 'ar'])->assertOk()
            ->assertJsonPath('data', [['code' => 'cod', 'label' => 'الدفع عند الاستلام']]);

        $wallet = PaymentReceivingWallet::factory()->create(['is_active' => true, 'created_by' => $this->admin->id]);
        DB::table('payment_receiving_wallet_currencies')->insert(['wallet_id' => $wallet->id, 'currency' => 'YER']);
        $this->bearer($this->customer)->getJson('/api/v1/payment-methods', ['Accept-Language' => 'ar'])->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1', ['code' => 'wallet_transfer', 'label' => 'التحويل عبر المحفظة']);

        $order = $this->order(OrderPaymentMethod::WalletTransfer);
        $this->assertSame([OrderStatus::PendingPayment, PaymentStatus::Pending], [$order->status, Payment::query()->value('status')]);

        // Wallet orders are never "collected".
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->collect($order)->assertUnprocessable()->assertJsonPath('code', 'PAYMENT_METHOD_NOT_AVAILABLE');
    }
}
