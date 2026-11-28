<?php

namespace Tests\Feature\Payments;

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
use Modules\Files\Models\PrivateFile;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\CheckoutService;
use Modules\Payments\Enums\PaymentStatus;
use Modules\Payments\Events\OrderPaid;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\PaymentReceivingWallet;
use Modules\Payments\Models\PaymentTransferAttempt;
use Modules\Payments\Services\ReceivingWalletService;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Services\DeliveryFeeService;
use Modules\Users\Models\Address;
use Tests\Feature\Auth\AuthTestCase;

/** P14 batch 3: wallet transfer submission and review (D-92, D-100 to D-106). */
class WalletTransferTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private User $admin;

    private User $customer;

    private Product $product;

    private PaymentReceivingWallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local', ['serve' => true]); // signed temporary links, as on the real private disk
        $this->admin = $this->userWithRoles(['system_admin']);
        $this->customer = $this->customer(['preferred_currency' => 'YER']);
        $this->product = Product::factory()->create(['status' => ProductStatus::Active, 'category_id' => Category::factory()->create()->id]);
        ProductTranslation::factory()->create(['product_id' => $this->product->id, 'locale' => 'ar', 'name' => 'قدر']);

        $this->actingAs($this->admin);
        app(PricingService::class)->setPrice($this->product, 'YER', '10000');
        app(StockService::class)->receive($this->product, Warehouse::factory()->create(['priority' => 1, 'is_active' => true]), 10);
        $this->wallet = app(ReceivingWalletService::class)->create(['wallet_type' => 'محفظة أ', 'wallet_number' => '777000111', 'holder_name' => 'متجر سوقنا'], ['YER'], $this->admin);
        $this->app['auth']->forgetGuards();
    }

    private function order(?User $buyer = null): Order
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

        return app(CheckoutService::class)->place($buyer, $address->load('deliveryZone'), OrderPaymentMethod::WalletTransfer, 'YER', 'k-'.uniqid('', true), null, null)['order'];
    }

    /** @param  array<string, mixed>  $overrides */
    private function submit(Order $order, array $overrides = [], ?User $as = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->bearer($as ?? $this->customer)->post("/api/v1/orders/{$order->public_id}/payment/transfer-attempts", array_merge([
            'wallet_id' => $this->wallet->id,
            'reference_number' => 'TRX-'.random_int(100000, 999999),
            'proof' => UploadedFile::fake()->image('proof.png', 400, 600),
        ], $overrides), ['Accept' => 'application/json']);
    }

    private function asFinance(): User
    {
        $user = $this->userWithRoles(['finance_staff']);
        $this->actingAsStaff($user);

        return $user;
    }

    private function verify(string $attemptId, string $amount = '21000'): TestResponse
    {
        return $this->postJson("/api/v1/admin/payment-transfers/{$attemptId}/verify", ['received_amount' => $amount], self::ORIGIN);
    }

    public function test_submitting_a_proof_is_not_payment_confirmation(): void
    {
        $order = $this->order();
        $this->assertSame(OrderStatus::PendingPayment, $order->status);

        $id = $this->submit($order, ['reference_number' => 'TRX-1001'])->assertCreated()
            ->assertJsonPath('data.status', 'pending_verification')
            ->assertJsonPath('data.wallet.number', '777000111')
            ->assertJsonPath('data.expected_amount', ['amount' => '21000.00', 'currency' => 'YER'])
            ->json('data.id');

        $this->assertSame(OrderStatus::PendingPayment, $order->refresh()->status, 'D-92: the proof is not a confirmation');
        $payment = Payment::query()->firstOrFail();
        $this->assertSame(PaymentStatus::PendingVerification, $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertDatabaseHas('payment_status_history', ['payment_id' => $payment->id, 'to_status' => 'pending_verification', 'reason' => 'transfer_submitted']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payments.transfer_submitted']);

        $file = PrivateFile::query()->firstOrFail();
        $this->assertSame(['payment_transfer_proof', 'image/png', null], [$file->purpose->value, $file->mime_type, $file->delete_after]);
        Storage::disk('local')->assertExists($file->path);
        $this->assertStringStartsWith('payment-proofs/', $file->path);

        $this->bearer($this->customer)->getJson("/api/v1/orders/{$order->public_id}/payment")->assertOk()
            ->assertJsonPath('data.status', 'pending_verification')
            ->assertJsonPath('data.attempts.0.id', $id)
            ->assertJsonPath('data.attempts.0.reference_number', 'TRX-1001');

        // D-105: no customer cancellation while the proof is under review.
        $this->bearer($this->customer)->postJson("/api/v1/orders/{$order->public_id}/cancel")->assertConflict()->assertJsonPath('code', 'ORDER_NOT_CANCELLABLE');
        // One attempt under review at a time.
        $this->submit($order)->assertConflict()->assertJsonPath('code', 'TRANSFER_ALREADY_UNDER_REVIEW');
    }

    public function test_verifying_pays_and_confirms_once(): void
    {
        Event::fake([OrderPaid::class]);
        $order = $this->order();
        $id = $this->submit($order)->json('data.id');
        $finance = $this->asFinance();

        $this->verify($id)->assertOk()->assertJsonPath('data.status', 'verified')->assertJsonPath('data.surplus', null);

        $this->assertSame(OrderStatus::Confirmed, $order->refresh()->status);
        $payment = Payment::query()->firstOrFail();
        $this->assertSame(PaymentStatus::Paid, $payment->status);
        $this->assertNotNull($payment->paid_at);
        $attempt = PaymentTransferAttempt::query()->firstOrFail();
        $this->assertSame([$finance->id], [$attempt->reviewed_by]);
        $this->assertNotNull($attempt->reviewed_at);
        $this->assertDatabaseHas('order_status_history', ['order_id' => $order->id, 'from_status' => 'pending_payment', 'to_status' => 'confirmed', 'actor_id' => $finance->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payments.transfer_verified']);
        Event::assertDispatchedTimes(OrderPaid::class, 1);

        // BR-216: never verified twice.
        $this->verify($id)->assertConflict()->assertJsonPath('code', 'TRANSFER_NOT_PENDING');
        $this->postJson("/api/v1/admin/payment-transfers/{$id}/reject", ['reason' => 'x'], self::ORIGIN)->assertConflict();
        Event::assertDispatchedTimes(OrderPaid::class, 1);
        $this->submit($order)->assertConflict()->assertJsonPath('code', 'PAYMENT_ALREADY_PAID');
    }

    public function test_only_the_full_amount_is_verified_and_a_surplus_is_recorded(): void
    {
        $order = $this->order();
        $id = $this->submit($order)->json('data.id');
        $this->asFinance();

        $this->verify($id, '20000')->assertUnprocessable()->assertJsonValidationErrors('received_amount');
        $this->verify($id, '21000.5')->assertUnprocessable()->assertJsonValidationErrors('received_amount'); // YER has no decimals
        $this->assertSame(PaymentStatus::PendingVerification, Payment::query()->value('status'));

        $this->verify($id, '21500')->assertOk()->assertJsonPath('data.surplus', ['amount' => '500.00', 'currency' => 'YER']);
        $this->assertDatabaseHas('payment_status_history', ['to_status' => 'paid', 'reason' => 'transfer_verified; surplus 500.00 YER to refund by hand']);
    }

    public function test_rejection_needs_a_reason_and_allows_three_attempts(): void
    {
        $order = $this->order();
        $first = $this->submit($order)->json('data.id');
        $this->asFinance();

        $this->postJson("/api/v1/admin/payment-transfers/{$first}/reject", ['reason' => '   '], self::ORIGIN)
            ->assertUnprocessable()->assertJsonPath('code', 'TRANSFER_REJECTION_REASON_REQUIRED');
        $this->postJson("/api/v1/admin/payment-transfers/{$first}/reject", ['reason' => 'لم يصل المبلغ'], self::ORIGIN)->assertOk()
            ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.rejection_reason', 'لم يصل المبلغ');
        $this->assertSame(PaymentStatus::Pending, Payment::query()->value('status'));
        $this->assertSame(OrderStatus::PendingPayment, $order->refresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payments.transfer_rejected']);

        $this->bearer($this->customer)->getJson("/api/v1/orders/{$order->public_id}/payment")->assertJsonPath('data.attempts.0.rejection_reason', 'لم يصل المبلغ');

        // D-101: up to three attempts per order.
        foreach ([2, 3] as $n) {
            $id = $this->submit($order)->assertCreated()->json('data.id');
            $this->asFinance();
            $this->postJson("/api/v1/admin/payment-transfers/{$id}/reject", ['reason' => "رفض {$n}"], self::ORIGIN)->assertOk();
        }
        $this->submit($order)->assertConflict()->assertJsonPath('code', 'TRANSFER_RESUBMISSION_NOT_ALLOWED');

        // After a rejection the customer may cancel again (nothing under review).
        $this->bearer($this->customer)->postJson("/api/v1/orders/{$order->public_id}/cancel")->assertOk();
    }

    public function test_submission_window_and_inputs(): void
    {
        $order = $this->order();

        $this->submit($order, ['proof' => UploadedFile::fake()->createWithContent('proof.png', 'not an image')])
            ->assertUnprocessable();
        $this->submit($order, ['proof' => UploadedFile::fake()->createWithContent('proof.pdf', "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n")])
            ->assertCreated();
        $this->asFinance();
        $this->postJson('/api/v1/admin/payment-transfers/'.PaymentTransferAttempt::query()->value('public_id').'/reject', ['reason' => 'x'], self::ORIGIN)->assertOk();

        $this->submit($order, ['reference_number' => '<script>'])->assertUnprocessable()->assertJsonValidationErrors('reference_number');
        $this->submit($order, ['wallet_id' => 999999])->assertUnprocessable()->assertJsonPath('code', 'RECEIVING_WALLET_INACTIVE');
        $sar = app(ReceivingWalletService::class)->create(['wallet_type' => 'محفظة ب', 'wallet_number' => '777000222', 'holder_name' => 'سوقنا'], ['SAR'], $this->admin);
        $this->submit($order, ['wallet_id' => $sar->id])->assertUnprocessable()->assertJsonPath('code', 'RECEIVING_WALLET_INACTIVE');
        $this->wallet->forceFill(['is_active' => false])->save();
        $this->submit($order)->assertUnprocessable()->assertJsonPath('code', 'RECEIVING_WALLET_INACTIVE');
        $this->wallet->forceFill(['is_active' => true])->save();

        $this->submit($order, as: $this->customer())->assertNotFound(); // another customer's order

        // D-100: 24 hours from the order.
        $this->travel(25)->hours();
        $this->submit($order)->assertConflict()->assertJsonPath('code', 'CONFLICT_STATE');
    }

    public function test_cod_orders_take_no_transfer(): void
    {
        $zone = DeliveryZone::factory()->create(['is_active' => true]);
        $this->actingAs($this->admin);
        app(DeliveryFeeService::class)->setFee($zone, 'YER', '1000', null, $this->admin);
        $this->app['auth']->forgetGuards();
        $cart = DB::table('carts')->insertGetId(['user_id' => $this->customer->id, 'currency' => 'YER', 'created_at' => now()]);
        DB::table('cart_items')->insert(['cart_id' => $cart, 'product_id' => $this->product->id, 'quantity' => 1, 'created_at' => now()]);
        $address = Address::factory()->create(['user_id' => $this->customer->id, 'delivery_zone_id' => $zone->id, 'is_active' => true]);
        $order = app(CheckoutService::class)->place($this->customer, $address->load('deliveryZone'), OrderPaymentMethod::Cod, 'YER', 'k-cod-transfer-0001', null, null)['order'];

        $this->submit($order)->assertUnprocessable()->assertJsonPath('code', 'PAYMENT_METHOD_NOT_AVAILABLE');
    }

    public function test_queue_proof_and_permissions(): void
    {
        $order = $this->order();
        $id = $this->submit($order, ['reference_number' => 'TRX-555'])->json('data.id');

        // The orders officer can view the queue and the proof, but not decide (D-104).
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->getJson('/api/v1/admin/payment-transfers', self::ORIGIN)->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.customer.id', $this->customer->public_id)
            ->assertJsonPath('data.0.order.id', $order->public_id);
        $this->getJson("/api/v1/admin/payment-transfers/{$id}/proof", self::ORIGIN)->assertOk()
            ->assertJsonPath('data.mime_type', 'image/png')->assertJsonPath('data.url', fn ($u) => is_string($u) && str_contains($u, 'payment-proofs/')); // the fake disk builds unsigned links
        $this->assertDatabaseHas('audit_logs', ['action' => 'payments.transfer_proof_viewed']);
        $this->verify($id)->assertForbidden();

        foreach (['customer_service', 'warehouse_staff', 'products_manager'] as $role) {
            $this->actingAsStaff($this->userWithRoles([$role]));
            $this->getJson("/api/v1/admin/payment-transfers/{$id}", self::ORIGIN)->assertForbidden();
            $this->getJson("/api/v1/admin/payment-transfers/{$id}/proof", self::ORIGIN)->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->bearer($this->customer)->getJson('/api/v1/admin/payment-transfers')->assertForbidden();

        // Details flag a reference number already used on the same wallet.
        $other = $this->order($this->customer());
        $this->app['auth']->forgetGuards();
        $dupe = $this->submit($other, ['reference_number' => 'TRX-555'], Order::query()->findOrFail($other->id)->user)->json('data.id');
        $this->asFinance();
        $this->getJson("/api/v1/admin/payment-transfers/{$dupe}", self::ORIGIN)->assertOk()
            ->assertJsonPath('data.reference_used_elsewhere', true)->assertJsonPath('data.attempt_number', 1);
    }

    public function test_wallet_edits_keep_the_submitted_snapshot_and_staff_never_review_their_own_order(): void
    {
        $order = $this->order();
        $id = $this->submit($order)->json('data.id');
        app(ReceivingWalletService::class)->update($this->wallet, ['wallet_number' => '777999999'], null, $this->admin);

        $this->asFinance();
        $this->getJson("/api/v1/admin/payment-transfers/{$id}", self::ORIGIN)->assertJsonPath('data.wallet.number', '777000111');

        $finance = $this->userWithRoles(['finance_staff', 'customer']);
        $own = $this->order($finance);
        $ownId = $this->submit($own, as: $finance)->json('data.id');
        $this->actingAsStaff($finance);
        $this->verify($ownId)->assertForbidden();
    }

    /** @return int reserved units of the product */
    private function reserved(): int
    {
        return (int) DB::table('product_stock')->where('product_id', $this->product->id)->value('quantity_reserved');
    }

    public function test_window_expiry_cancels_the_order_and_frees_the_stock(): void
    {
        $order = $this->order();
        $this->assertSame(2, $this->reserved());

        $this->travel(23)->hours();
        $this->artisan('payments:expire-transfers')->expectsOutput('Expired orders: 0')->assertSuccessful();
        $this->assertSame(OrderStatus::PendingPayment, $order->refresh()->status);

        $this->travel(2)->hours();
        $this->artisan('payments:expire-transfers')->expectsOutput('Expired orders: 1')->assertSuccessful();

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame('transfer_window_expired', $order->cancellation_reason);
        $this->assertSame(PaymentStatus::Expired, Payment::query()->value('status'));
        $this->assertSame(0, $this->reserved(), 'D-64: released on cancel');
        $this->assertDatabaseHas('payment_status_history', ['from_status' => 'pending', 'to_status' => 'expired', 'actor_id' => null]);
        $this->assertDatabaseHas('order_status_history', ['order_id' => $order->id, 'from_status' => 'pending_payment', 'to_status' => 'cancelled', 'actor_id' => null]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payments.transfer_window_expired']);

        $this->artisan('payments:expire-transfers')->expectsOutput('Expired orders: 0');
        $this->submit($order)->assertConflict();
    }

    public function test_expiry_skips_proofs_under_review_and_cod_orders(): void
    {
        $reviewed = $this->order();
        $this->submit($reviewed)->assertCreated();
        $rejected = $this->order($other = $this->customer());
        $id = $this->submit($rejected, as: $other)->json('data.id');
        $this->asFinance();
        $this->postJson("/api/v1/admin/payment-transfers/{$id}/reject", ['reason' => 'لم يصل'], self::ORIGIN)->assertOk();

        $this->travel(25)->hours();
        $this->artisan('payments:expire-transfers')->expectsOutput('Expired orders: 1');

        // D-100: no review deadline. A rejected order with nothing under review does expire.
        $this->assertSame([OrderStatus::PendingPayment, PaymentStatus::PendingVerification], [$reviewed->refresh()->status, Payment::query()->where('order_id', $reviewed->id)->value('status')]);
        $this->assertSame(OrderStatus::Cancelled, $rejected->refresh()->status);
    }

    public function test_no_expiry_while_the_window_setting_is_unset(): void
    {
        $order = $this->order();
        DB::table('store_settings')->where('setting_key', 'payments.transfer_submission_minutes')->update(['value' => null]);

        $this->travel(30)->days();
        $this->artisan('payments:expire-transfers')->expectsOutput('Expired orders: 0');
        $this->assertSame(OrderStatus::PendingPayment, $order->refresh()->status);
        $this->submit($order)->assertCreated(); // no deadline either
    }
}
