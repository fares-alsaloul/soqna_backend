<?php

namespace Tests\Feature\Returns;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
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
use Modules\Orders\Events\OrderCancelled;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\CheckoutService;
use Modules\Orders\Services\OrderStateMachine;
use Modules\Payments\Enums\PaymentStatus;
use Modules\Payments\Events\RefundCompleted;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Refund;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Services\DeliveryFeeService;
use Modules\Users\Models\Address;
use Tests\Feature\Auth\AuthTestCase;

/** P15 batch 4: refunds (prompt test 12, operational part) and the simple dispute log (D-57, D-112). */
class RefundAndDisputeTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private User $admin;

    private User $customer;

    private Product $pot;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = $this->userWithRoles(['system_admin']);
        $this->customer = $this->customer(['preferred_currency' => 'YER']);
        $this->actingAs($this->admin);
        $this->pot = Product::factory()->create(['status' => ProductStatus::Active, 'category_id' => Category::factory()->create()->id]);
        ProductTranslation::factory()->create(['product_id' => $this->pot->id, 'locale' => 'ar', 'name' => 'قدر']);
        app(PricingService::class)->setPrice($this->pot, 'YER', '10000');
        app(StockService::class)->receive($this->pot, Warehouse::factory()->create(['priority' => 1, 'is_active' => true]), 10);
        $this->app['auth']->forgetGuards();
    }

    /** 3 pots, delivery 1000, total 31000. */
    private function order(OrderPaymentMethod $method = OrderPaymentMethod::Cod): Order
    {
        $zone = DeliveryZone::factory()->create(['is_active' => true]);
        $this->actingAs($this->admin);
        app(DeliveryFeeService::class)->setFee($zone, 'YER', '1000', null, $this->admin);
        $this->app['auth']->forgetGuards();
        $cart = DB::table('carts')->where('user_id', $this->customer->id)->value('id')
            ?? DB::table('carts')->insertGetId(['user_id' => $this->customer->id, 'currency' => 'YER', 'created_at' => now()]);
        DB::table('cart_items')->insert(['cart_id' => $cart, 'product_id' => $this->pot->id, 'quantity' => 3, 'created_at' => now()]);
        $address = Address::factory()->create(['user_id' => $this->customer->id, 'delivery_zone_id' => $zone->id, 'is_active' => true]);

        return app(CheckoutService::class)->place($this->customer, $address->load('deliveryZone'), $method, 'YER', 'k-'.uniqid('', true), null, null)['order'];
    }

    private function delivered(): Order
    {
        $order = $this->order();
        foreach ([OrderStatus::Preparing, OrderStatus::Shipped] as $to) {
            app(OrderStateMachine::class)->transition($order, $to, $this->admin);
        }
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cod-collection", ['amount' => '31000'], self::ORIGIN + ['Idempotency-Key' => 'rf-'.uniqid('', true)])->assertOk();
        $this->app['auth']->forgetGuards();

        return $order->refresh();
    }

    /** Registers, approves and receives a return of the given pots; returns the return id. */
    private function returned(Order $order, int $quantity, string $reason = 'defect'): string
    {
        $item = (int) DB::table('order_items')->where('order_id', $order->id)->value('id');
        $this->actingAsStaff($this->userWithRoles(['customer_service']));
        $id = (string) $this->postJson('/api/v1/admin/returns', ['order_id' => $order->public_id, 'reason_type' => $reason, 'items' => [['item_id' => $item, 'quantity' => $quantity]]], self::ORIGIN)->json('data.id');
        $this->postJson("/api/v1/admin/returns/{$id}/decision", ['decision' => 'approve'], self::ORIGIN)->assertOk();
        $this->postJson("/api/v1/admin/returns/{$id}/receive", [], self::ORIGIN)->assertOk();

        return $id;
    }

    private function complete(string $refundId, array $body = ['reference_number' => 'CASH-1']): TestResponse
    {
        return $this->post("/api/v1/admin/refunds/{$refundId}/complete", $body, self::ORIGIN + ['Accept' => 'application/json']);
    }

    public function test_received_return_creates_one_pending_refund_and_completing_it_settles_everything(): void
    {
        Event::fake([RefundCompleted::class]);
        $order = $this->delivered();
        $returnId = $this->returned($order, 2);

        $refund = Refund::query()->firstOrFail();
        $this->assertSame(['20000.00', 'cash', 'pending'], [(string) $refund->amount, $refund->method->value, $refund->status->value]);
        $this->assertSame(1, Refund::query()->count());

        $finance = $this->userWithRoles(['finance_staff']);
        $this->actingAsStaff($finance);
        $this->getJson('/api/v1/admin/refunds?status=pending', self::ORIGIN)->assertOk()->assertJsonPath('data.0.return_id', $returnId);
        $this->complete($refund->public_id, ['reference_number' => 'CASH-77', 'proof' => UploadedFile::fake()->image('r.png')])->assertOk()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.reference_number', 'CASH-77')->assertJsonPath('data.has_proof', true);

        $this->assertSame(PaymentStatus::PartiallyRefunded, Payment::query()->value('status'));
        $this->assertDatabaseHas('returns', ['public_id' => $returnId, 'status' => 'refunded']);
        $this->assertDatabaseMissing('disputes', ['order_id' => $order->id, 'status' => 'open']); // D-112
        $this->assertDatabaseHas('audit_logs', ['action' => 'refunds.completed']);
        Event::assertDispatchedTimes(RefundCompleted::class, 1);

        $this->complete($refund->public_id)->assertConflict(); // never twice
        Event::assertDispatchedTimes(RefundCompleted::class, 1);

        // The rest of the order: the payment becomes fully refunded (31000 incl. delivery for a store fault, D-109).
        $this->returned($order, 1);
        $this->actingAsStaff($finance);
        $last = Refund::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame('11000.00', (string) $last->amount);
        $this->complete($last->public_id)->assertOk();
        $this->assertSame(PaymentStatus::Refunded, Payment::query()->value('status'));
    }

    public function test_prompt_12_cancelling_a_paid_order_releases_stock_creates_a_refund_and_announces_it(): void
    {
        Event::fake([OrderCancelled::class]);
        DB::table('payment_receiving_wallets')->insert(['id' => 1, 'wallet_type' => 'w', 'wallet_number' => '1', 'holder_name' => 'h', 'is_active' => true, 'sort_order' => 0, 'created_by' => $this->admin->id, 'created_at' => now()]);
        DB::table('payment_receiving_wallet_currencies')->insert(['wallet_id' => 1, 'currency' => 'YER']);
        $order = $this->order(OrderPaymentMethod::WalletTransfer);
        Payment::query()->where('order_id', $order->id)->update(['status' => 'paid', 'paid_at' => now()]); // verified transfer
        DB::table('orders')->where('id', $order->id)->update(['status' => 'confirmed']);
        $this->assertSame(3, (int) DB::table('product_stock')->where('product_id', $this->pot->id)->value('quantity_reserved'));

        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cancel", ['reason' => 'نفاد عند الفحص'], self::ORIGIN)->assertOk();

        $this->assertSame(0, (int) DB::table('product_stock')->where('product_id', $this->pot->id)->value('quantity_reserved'));
        $refund = Refund::query()->firstOrFail();
        $this->assertSame(['31000.00', 'manual_transfer', 'pending', "cancel:{$order->id}"], [(string) $refund->amount, $refund->method->value, $refund->status->value, $refund->idempotency_key]);
        $this->assertSame(PaymentStatus::Paid, Payment::query()->value('status'), 'still paid until the refund is completed');
        Event::assertDispatched(OrderCancelled::class);
    }

    public function test_cancelling_an_unpaid_order_creates_no_refund(): void
    {
        $order = $this->order();
        $this->bearer($this->customer)->postJson("/api/v1/orders/{$order->public_id}/cancel")->assertOk();

        $this->assertSame(0, Refund::query()->count());
        $this->assertSame(PaymentStatus::Voided, Payment::query()->value('status'));
    }

    public function test_refund_by_decision_is_idempotent_and_capped(): void
    {
        $order = $this->delivered();
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $post = fn (string $amount, string $key = 'refund-key-000001') => $this->postJson('/api/v1/admin/refunds',
            ['order_id' => $order->public_id, 'amount' => $amount, 'notes' => 'تسوية'], self::ORIGIN + ['Idempotency-Key' => $key]);

        $first = $post('1000')->assertCreated()->json('data.id');
        $this->assertSame($first, $post('1000')->assertCreated()->json('data.id'));
        $this->assertSame(1, Refund::query()->count());
        $post('2000')->assertConflict()->assertJsonPath('code', 'DUPLICATE_REQUEST');
        $post('30001', 'refund-key-000002')->assertUnprocessable()->assertJsonValidationErrors('amount'); // 31000 - 1000 left
        $post('100.5', 'refund-key-000003')->assertUnprocessable()->assertJsonValidationErrors('amount'); // YER: no decimals
        $this->postJson('/api/v1/admin/refunds', ['order_id' => $order->public_id, 'amount' => '10', 'notes' => 'x'], self::ORIGIN)
            ->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');
        $post('30000', 'refund-key-000004')->assertCreated();
        $post('1', 'refund-key-000005')->assertConflict(); // nothing left
    }

    public function test_dispute_log(): void
    {
        $order = $this->delivered();
        $this->actingAsStaff($this->userWithRoles(['customer_service']));

        $id = $this->postJson('/api/v1/admin/disputes', ['order_id' => $order->public_id, 'type' => 'complaint', 'notes' => 'تأخر التوصيل'], self::ORIGIN)
            ->assertCreated()->assertJsonPath('data.status', 'open')->json('data.id');
        $this->postJson('/api/v1/admin/disputes', ['order_id' => $order->public_id, 'type' => 'return', 'notes' => 'x'], self::ORIGIN)->assertUnprocessable();
        $this->postJson('/api/v1/admin/disputes', ['order_id' => $order->public_id, 'item_id' => 999999, 'type' => 'complaint', 'notes' => 'x'], self::ORIGIN)->assertUnprocessable();

        $this->postJson("/api/v1/admin/disputes/{$id}/close", [], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('resolution');
        $this->postJson("/api/v1/admin/disputes/{$id}/close", ['resolution' => 'اعتذار وخصم قادم'], self::ORIGIN)->assertOk()->assertJsonPath('data.status', 'closed');
        $this->postJson("/api/v1/admin/disputes/{$id}/close", ['resolution' => 'x'], self::ORIGIN)->assertConflict();

        // A return dispute follows its return (D-112).
        $item = (int) DB::table('order_items')->where('order_id', $order->id)->value('id');
        $this->postJson('/api/v1/admin/returns', ['order_id' => $order->public_id, 'reason_type' => 'defect', 'items' => [['item_id' => $item, 'quantity' => 1]]], self::ORIGIN)->assertCreated();
        $returnDispute = (int) DB::table('disputes')->where('dispute_type', 'return')->value('id');
        $this->postJson("/api/v1/admin/disputes/{$returnDispute}/close", ['resolution' => 'x'], self::ORIGIN)->assertConflict();
        $this->getJson('/api/v1/admin/disputes?status=open', self::ORIGIN)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.type', 'return');
        $this->assertDatabaseHas('audit_logs', ['action' => 'disputes.closed']);
    }

    public function test_permissions(): void
    {
        $order = $this->delivered();

        $this->actingAsStaff($this->userWithRoles(['customer_service']));
        $this->getJson('/api/v1/admin/refunds', self::ORIGIN)->assertForbidden();
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $this->getJson('/api/v1/admin/disputes', self::ORIGIN)->assertForbidden();
        $this->actingAsStaff($this->userWithRoles(['warehouse_staff']));
        $this->postJson('/api/v1/admin/disputes', ['order_id' => $order->public_id, 'type' => 'complaint', 'notes' => 'x'], self::ORIGIN)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->bearer($this->customer)->getJson('/api/v1/admin/refunds')->assertForbidden();
    }
}
