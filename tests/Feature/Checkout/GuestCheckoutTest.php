<?php

namespace Tests\Feature\Checkout;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Modules\Cart\Models\Cart;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\PricingService;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Models\Order;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Services\DeliveryFeeService;
use Tests\Feature\Auth\AuthTestCase;

/** D-166: buying without signing in. Guest cart, OTP for the phone, optional account, tracking by number and phone. */
class GuestCheckoutTest extends AuthTestCase
{
    private const PHONE = '+967771234567';

    private User $admin;

    private DeliveryZone $zone;

    private Warehouse $warehouse;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->admin = $this->userWithRoles(['system_admin']);
        $this->warehouse = Warehouse::factory()->create(['priority' => 1, 'is_active' => true]);
        $this->zone = DeliveryZone::factory()->create(['city' => 'صنعاء', 'area' => 'حدة', 'is_active' => true]);
        $this->actingAs($this->admin);
        app(DeliveryFeeService::class)->setFee($this->zone, 'YER', '1500', null, $this->admin);
        $this->app['auth']->forgetGuards();
        $this->token = str_repeat('a1B2_c3D4-', 4);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function product(string $price = '15000', int $stock = 10): Product
    {
        $p = Product::factory()->create(['status' => ProductStatus::Active, 'category_id' => Category::factory()->create()->id]);
        ProductTranslation::factory()->create(['product_id' => $p->id, 'locale' => 'ar', 'name' => 'قدر']);
        $this->actingAs($this->admin);
        app(PricingService::class)->setPrice($p, 'YER', $price);
        app(StockService::class)->receive($p, $this->warehouse, $stock);
        $this->app['auth']->forgetGuards();
        Carbon::setTestNow(now()->addSecond());

        return $p;
    }

    /** @return array<string, string> */
    private function guest(?string $token = null): array
    {
        return ['X-Cart-Token' => $token ?? $this->token];
    }

    private function code(): string
    {
        $this->postJson('/api/v1/guest/checkout/request-otp', ['phone' => '0771234567'])->assertOk();

        return (string) $this->otp->lastCodeFor(self::PHONE);
    }

    /** @param  array<string, mixed>  $overrides */
    private function order(array $overrides = [], string $key = 'guest-order-key-0001'): TestResponse
    {
        return $this->postJson('/api/v1/guest/orders', array_merge([
            'name' => 'سعيد',
            'phone' => '0771234567',
            'otp' => $this->code(),
            'delivery_zone_id' => $this->zone->id,
            'address_line' => 'شارع حدة',
            'payment_method' => 'cod',
            'currency' => 'YER',
            'create_account' => false,
        ], $overrides), $this->guest() + ['Idempotency-Key' => $key]);
    }

    public function test_a_guest_fills_a_cart_without_signing_in(): void
    {
        $p = $this->product();
        // Browsing never writes a cart row; the first change does.
        $this->getJson('/api/v1/guest/cart', $this->guest())->assertOk()->assertJsonPath('data.items_count', 0);
        $this->assertSame(0, Cart::query()->whereNull('user_id')->count());

        $this->putJson("/api/v1/guest/cart/items/{$p->public_id}", ['quantity' => 2], $this->guest())->assertOk()
            ->assertJsonPath('data.items_count', 2)
            ->assertJsonPath('data.items_subtotal', ['amount' => '30000', 'currency' => 'YER']);
        $this->getJson('/api/v1/guest/cart', $this->guest())->assertOk()->assertJsonPath('data.items.0.quantity', 2);
        // Another device has its own cart; a bad token is refused.
        $this->getJson('/api/v1/guest/cart', $this->guest(str_repeat('z', 40)))->assertOk()->assertJsonPath('data.items_count', 0);
        $this->getJson('/api/v1/guest/cart', $this->guest('short'))->assertUnprocessable();

        // The payment methods and the store's wallets are public, for the guest checkout and its transfer.
        $this->getJson('/api/v1/payment-methods?currency=YER')->assertOk()->assertJsonPath('data.0.code', 'cod');
        $this->getJson('/api/v1/payment-receiving-wallets?currency=YER')->assertOk();

        $this->postJson('/api/v1/guest/checkout/quote', ['delivery_zone_id' => $this->zone->id], $this->guest())->assertOk()
            ->assertJsonPath('data.grand_total', ['amount' => '31500', 'currency' => 'YER']);
    }

    public function test_guest_order_without_an_account(): void
    {
        $p = $this->product();
        $this->putJson("/api/v1/guest/cart/items/{$p->public_id}", ['quantity' => 1], $this->guest())->assertOk();

        $res = $this->order()->assertCreated()
            ->assertJsonPath('data.account', 'guest')
            ->assertJsonPath('data.order.status', 'confirmed')
            ->assertJsonPath('data.order.grand_total', ['amount' => '16500.00', 'currency' => 'YER']);
        $this->assertNotNull($res->json('data.token'));

        $buyer = User::query()->where('phone', self::PHONE)->firstOrFail();
        $this->assertTrue($buyer->is_guest);
        $this->getJson('/api/v1/guest/cart', $this->guest())->assertJsonPath('data.items_count', 0);

        // The device's token opens the order (to follow it or send a transfer proof).
        $orderId = $res->json('data.order.id');
        $this->withToken((string) $res->json('data.token'))->getJson("/api/v1/orders/{$orderId}")->assertOk();
        $this->app['auth']->forgetGuards();

        // A guest has no password anyone knows.
        $this->withHeaders(['Authorization' => ''])->postJson('/api/v1/auth/login', ['phone' => self::PHONE, 'password' => 'whatever1'])->assertUnauthorized();
    }

    public function test_the_phone_must_be_confirmed_by_the_code(): void
    {
        $p = $this->product();
        $this->putJson("/api/v1/guest/cart/items/{$p->public_id}", ['quantity' => 1], $this->guest())->assertOk();
        $this->code();

        $this->postJson('/api/v1/guest/orders', [
            'name' => 'سعيد', 'phone' => '0771234567', 'otp' => '000000', 'delivery_zone_id' => $this->zone->id,
            'address_line' => 'شارع', 'payment_method' => 'cod', 'currency' => 'YER', 'create_account' => false,
        ], $this->guest() + ['Idempotency-Key' => 'guest-order-key-0002'])->assertUnprocessable();
        $this->assertSame(0, Order::query()->count());
    }

    public function test_ticking_create_account_signs_up_with_the_same_order(): void
    {
        $p = $this->product();
        $this->putJson("/api/v1/guest/cart/items/{$p->public_id}", ['quantity' => 1], $this->guest())->assertOk();

        $this->order(['create_account' => true, 'password' => 'secret-pass-1'])->assertCreated()
            ->assertJsonPath('data.account', 'created');
        $buyer = User::query()->where('phone', self::PHONE)->firstOrFail();
        $this->assertFalse($buyer->is_guest);
        $this->assertTrue($buyer->roles()->where('code', 'customer')->exists());

        $this->postJson('/api/v1/auth/login', ['phone' => self::PHONE, 'password' => 'secret-pass-1'])->assertOk();
        $this->assertSame(1, Order::query()->where('user_id', $buyer->id)->count());

        // A password is needed when the box is ticked.
        $this->putJson("/api/v1/guest/cart/items/{$p->public_id}", ['quantity' => 1], $this->guest())->assertOk();
        $this->postJson('/api/v1/guest/orders', [
            'name' => 'سعيد', 'phone' => '0771234567', 'otp' => '123456', 'delivery_zone_id' => $this->zone->id,
            'address_line' => 'شارع', 'payment_method' => 'cod', 'currency' => 'YER', 'create_account' => true,
        ], $this->guest() + ['Idempotency-Key' => 'guest-order-key-0003'])->assertUnprocessable()->assertJsonValidationErrors('password', 'errors');
    }

    public function test_registering_later_with_the_same_phone_keeps_the_guest_orders(): void
    {
        $p = $this->product();
        $this->putJson("/api/v1/guest/cart/items/{$p->public_id}", ['quantity' => 1], $this->guest())->assertOk();
        $this->order()->assertCreated();
        $guestId = User::query()->where('phone', self::PHONE)->value('id');

        $this->postJson('/api/v1/auth/register/request-otp', ['phone' => '0771234567'])->assertOk();
        $this->postJson('/api/v1/auth/register', [
            'name' => 'سعيد علي', 'phone' => '0771234567', 'password' => 'secret-pass-1',
            'otp' => $this->otp->lastCodeFor(self::PHONE),
        ])->assertOk();

        $user = User::query()->where('phone', self::PHONE)->firstOrFail();
        $this->assertSame($guestId, $user->id);
        $this->assertFalse($user->is_guest);
        $this->assertSame(1, Order::query()->where('user_id', $user->id)->count());
    }

    public function test_a_staff_phone_cannot_buy_and_gains_no_customer_role(): void
    {
        $staff = $this->userWithRoles(['system_admin'], ['phone' => self::PHONE]);
        $p = $this->product();
        $this->putJson("/api/v1/guest/cart/items/{$p->public_id}", ['quantity' => 1], $this->guest())->assertOk();

        $this->order()->assertStatus(409)->assertJsonPath('code', 'PHONE_BELONGS_TO_STAFF');
        $this->assertSame(0, Order::query()->count());
        $this->assertFalse($staff->roles()->where('code', 'customer')->exists());
        $this->getJson('/api/v1/guest/cart', $this->guest())->assertJsonPath('data.items_count', 1); // the cart is kept
    }

    public function test_an_existing_customer_account_gets_the_order(): void
    {
        $customer = $this->customer(['phone' => self::PHONE]);
        $p = $this->product();
        $this->putJson("/api/v1/guest/cart/items/{$p->public_id}", ['quantity' => 1], $this->guest())->assertOk();

        $id = $this->order()->assertCreated()->assertJsonPath('data.account', 'existing')->json('data.order.id');
        $this->assertSame($customer->id, Order::query()->where('public_id', $id)->value('user_id'));
    }

    public function test_a_retry_with_the_same_key_returns_the_same_order(): void
    {
        $p = $this->product();
        $this->putJson("/api/v1/guest/cart/items/{$p->public_id}", ['quantity' => 1], $this->guest())->assertOk();
        $first = $this->order()->assertCreated()->json('data.order.id');

        $this->postJson('/api/v1/guest/orders', [
            'name' => 'سعيد', 'phone' => '0771234567', 'otp' => '000000', 'delivery_zone_id' => $this->zone->id,
            'address_line' => 'شارع حدة', 'payment_method' => 'cod', 'currency' => 'YER', 'create_account' => false,
        ], $this->guest() + ['Idempotency-Key' => 'guest-order-key-0001'])->assertOk()
            ->assertJsonPath('data.order.id', $first)->assertJsonPath('data.token', null);
        $this->assertSame(1, Order::query()->count());
    }

    public function test_tracking_by_number_and_phone_without_the_address(): void
    {
        $p = $this->product();
        $this->putJson("/api/v1/guest/cart/items/{$p->public_id}", ['quantity' => 1], $this->guest())->assertOk();
        $id = (string) $this->order()->assertCreated()->json('data.order.id');
        $number = substr($id, -8);

        $res = $this->getJson('/api/v1/orders/track?number='.strtolower($number).'&phone=0771234567')->assertOk()
            ->assertJsonPath('data.id', $id)->assertJsonPath('data.status', 'confirmed');
        $this->assertArrayNotHasKey('delivery_address', $res->json('data'));
        $this->getJson('/api/v1/orders/track?number='.$number.'&phone=0779999999')->assertNotFound();
    }

    public function test_signing_in_merges_the_guest_cart(): void
    {
        $p = $this->product();
        $q = $this->product('9000');
        $this->putJson("/api/v1/guest/cart/items/{$p->public_id}", ['quantity' => 3], $this->guest())->assertOk();
        $customer = $this->customer();
        $this->bearer($customer)->putJson("/api/v1/cart/items/{$q->public_id}", ['quantity' => 1])->assertOk();

        $this->bearer($customer)->postJson('/api/v1/cart/merge', ['cart_token' => $this->token])->assertOk()
            ->assertJsonPath('data.items_count', 4);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/guest/cart', $this->guest())->assertJsonPath('data.items_count', 0);
    }
}
