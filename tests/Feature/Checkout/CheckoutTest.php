<?php

namespace Tests\Feature\Checkout;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\PricingService;
use Modules\Currency\Services\ExchangeRateService;
use Modules\Inventory\Enums\StockReservationStatus;
use Modules\Inventory\Models\StockReservation;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Events\CommissionAmountUnavailable;
use Modules\Orders\Events\OrderPlaced;
use Modules\Orders\Events\ReferralAttributedToOrder;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType as Type;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Services\CommissionRuleService;
use Modules\Referrals\Services\ReferralLinkService;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Services\DeliveryFeeService;
use Modules\Users\Models\Address;
use Tests\Feature\Auth\AuthTestCase;

/** P13 batch 2: placing an order (prompt tests 7, 8, 9, 11, 18; snapshots; idempotency). */
class CheckoutTest extends AuthTestCase
{
    private const UA = ['User-Agent' => 'Dart/3.14 (dart:io)'];

    private User $admin;

    private User $customer;

    private Warehouse $warehouse;

    private DeliveryZone $zone;

    private int $keySeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->admin = $this->userWithRoles(['system_admin']);
        $this->customer = $this->customer(['preferred_currency' => 'YER']);
        $this->warehouse = Warehouse::factory()->create(['priority' => 1, 'is_active' => true]);
        $this->zone = DeliveryZone::factory()->create(['city' => 'صنعاء', 'area' => 'حدة', 'is_active' => true]);
        $this->asAdmin(fn () => app(DeliveryFeeService::class)->setFee($this->zone, 'YER', '1500', null, $this->admin));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function asAdmin(callable $fn): mixed
    {
        $this->actingAs($this->admin);
        $result = $fn();
        $this->app['auth']->forgetGuards();

        return $result;
    }

    private function product(string $price = '15000', int $stock = 10, ?string $rate = '10'): Product
    {
        $p = Product::factory()->create(['status' => ProductStatus::Active, 'is_marketable' => true, 'category_id' => Category::factory()->create()->id]);
        ProductTranslation::factory()->create(['product_id' => $p->id, 'locale' => 'ar', 'name' => 'قدر']);
        ProductTranslation::factory()->create(['product_id' => $p->id, 'locale' => 'en', 'name' => 'Pot']);
        $this->asAdmin(function () use ($p, $price, $stock, $rate) {
            app(PricingService::class)->setPrice($p, 'YER', $price);
            app(StockService::class)->receive($p, $this->warehouse, $stock);
            if ($rate !== null) {
                app(CommissionRuleService::class)->createVersion($p, Type::Percentage, null, $rate, [], null, null, $this->admin);
            }
        });
        Carbon::setTestNow(now()->addSecond());

        return $p;
    }

    /** @return array{0: User, 1: ReferralLink} */
    private function marketerLink(Product $product, ?User $user = null): array
    {
        $user ??= $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $user->id, 'status' => ResellerApplicationStatus::Approved]);
        $profile = ResellerProfile::query()->where('user_id', $user->id)->first()
            ?? ResellerProfile::factory()->create(['user_id' => $user->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);

        return [$user, app(ReferralLinkService::class)->linkFor($profile, $product)];
    }

    private function address(?User $user = null): Address
    {
        return Address::factory()->create(['user_id' => ($user ?? $this->customer)->id, 'delivery_zone_id' => $this->zone->id, 'is_active' => true]);
    }

    private function addToCart(User $user, Product $product, int $quantity = 1): void
    {
        $this->app['auth']->forgetGuards();
        $this->bearer($user)->putJson("/api/v1/cart/items/{$product->public_id}", ['quantity' => $quantity])->assertOk();
    }

    /** @param  array<string, mixed>  $extra */
    private function place(User $user, array $extra = [], ?string $key = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->bearer($user)->postJson('/api/v1/orders', array_merge([
            'address_id' => $this->address($user)->id, 'payment_method' => 'cod', 'currency' => 'YER',
        ], $extra), ['Idempotency-Key' => $key ?? 'order-key-'.str_pad((string) ++$this->keySeq, 8, '0', STR_PAD_LEFT)]);
    }

    private function visit(ReferralLink $link, Product $product, User $buyer): void
    {
        $this->app['auth']->forgetGuards();
        $this->bearer($buyer)->postJson('/api/v1/referrals/visits', ['link_code' => $link->short_code, 'product_id' => $product->public_id], self::UA)->assertOk();
    }

    public function test_cod_order_with_totals_reservation_snapshots_and_history(): void
    {
        Event::fake([OrderPlaced::class]);
        $p = $this->product('15000');
        $this->addToCart($this->customer, $p, 2);

        $response = $this->place($this->customer, ['grand_total' => '1', 'unit_price' => '1'])->assertCreated()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.payment_method', 'cod')
            ->assertJsonPath('data.items_subtotal', ['amount' => '30000.00', 'currency' => 'YER'])
            ->assertJsonPath('data.delivery_fee', ['amount' => '1500.00', 'currency' => 'YER'])
            ->assertJsonPath('data.grand_total', ['amount' => '31500.00', 'currency' => 'YER'])
            ->assertJsonPath('data.items.0.name', 'Pot') // the test client sends Accept-Language: en
            ->assertJsonPath('data.delivery_address.city', 'صنعاء');

        $order = Order::query()->firstOrFail();
        $this->assertSame(StockReservationStatus::Active, StockReservation::query()->firstOrFail()->status);
        $this->assertSame(2, StockReservation::query()->value('quantity'));
        $this->assertSame([null, 'confirmed'], [DB::table('order_status_history')->value('from_status'), DB::table('order_status_history')->value('to_status')]);
        $this->assertSame(0, DB::table('cart_items')->count(), 'cart emptied');
        Event::assertDispatched(OrderPlaced::class);
        foreach (['commission', 'reseller', 'referral'] as $hidden) {
            $this->assertStringNotContainsString($hidden, (string) $response->getContent());
        }
        $this->assertNotNull($order->checkout_key);
    }

    public function test_same_idempotency_key_returns_the_same_order(): void
    {
        $p = $this->product();
        $this->addToCart($this->customer, $p, 1);

        $first = $this->place($this->customer, [], 'same-key-0000000001')->assertCreated()->json('data.id');
        $this->addToCart($this->customer, $p, 1); // even with a new cart
        $this->place($this->customer, [], 'same-key-0000000001')->assertOk()->assertJsonPath('data.id', $first);

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, StockReservation::query()->count());
    }

    public function test_idempotency_key_is_required(): void
    {
        $this->bearer($this->customer)->postJson('/api/v1/orders', ['address_id' => 1, 'payment_method' => 'cod', 'currency' => 'YER'])
            ->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key', 'errors');
    }

    public function test_prompt_9_attributed_lines_capture_marketer_link_and_unit_commission(): void
    {
        Event::fake([ReferralAttributedToOrder::class]);
        $referred = $this->product('15000', rate: '10');
        $plain = $this->product('5000');
        [, $link] = $this->marketerLink($referred);
        $this->visit($link, $referred, $this->customer);

        $this->addToCart($this->customer, $referred, 3);
        $this->addToCart($this->customer, $plain, 1);
        $this->place($this->customer, ['reseller_id' => 'SOMEONE'])->assertCreated();

        $line = OrderItem::query()->where('product_id', $referred->id)->firstOrFail();
        $this->assertNotNull($line->referral_attribution_id);
        $this->assertSame('percentage', $line->commission_type);
        $this->assertSame('1500.00', $line->commission_unit_amount);
        $this->assertSame('10.00', $line->commission_rate_percent);
        $this->assertSame('percentage', $line->commission_amount_source);

        $other = OrderItem::query()->where('product_id', $plain->id)->firstOrFail();
        $this->assertNull($other->referral_attribution_id);
        $this->assertNull($other->commission_unit_amount);

        $this->assertSame(1, $link->refresh()->orders_count);
        Event::assertDispatchedTimes(ReferralAttributedToOrder::class, 1);
    }

    public function test_prompt_8_visitor_clicks_registers_then_buys(): void
    {
        $p = $this->product();
        [, $link] = $this->marketerLink($p);

        $token = $this->postJson('/api/v1/referrals/visitors')->json('data.visitor_token');
        $this->postJson('/api/v1/referrals/visits', ['link_code' => $link->short_code, 'product_id' => $p->public_id, 'visitor_token' => $token], self::UA)->assertOk();

        config(['souqna.otp.fixed_code' => '123456']);
        $this->postJson('/api/v1/auth/register/request-otp', ['phone' => '779000222'])->assertOk();
        $this->postJson('/api/v1/auth/register', [
            'name' => 'عميل', 'phone' => '779000222', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
            'otp' => '123456', 'visitor_token' => $token,
        ])->assertOk();
        $buyer = User::query()->where('phone', '+967779000222')->firstOrFail();

        $this->addToCart($buyer, $p, 1);
        $this->place($buyer)->assertCreated();

        $this->assertNotNull(OrderItem::query()->value('referral_attribution_id'));
        $this->assertSame($link->id, DB::table('referral_attributions')->where('id', OrderItem::query()->value('referral_attribution_id'))->value('referral_link_id'));
    }

    /** P26 referral fraud: a token the server never issued, or one that never clicked, attributes nothing. */
    public function test_p26_forged_or_unused_visitor_tokens_attribute_nothing(): void
    {
        $p = $this->product();
        [, $link] = $this->marketerLink($p);
        // A real visitor clicks, but the buyer below never had that token.
        $clicked = $this->postJson('/api/v1/referrals/visitors')->json('data.visitor_token');
        $this->postJson('/api/v1/referrals/visits', ['link_code' => $link->short_code, 'product_id' => $p->public_id, 'visitor_token' => $clicked], self::UA)->assertOk();
        $unused = $this->postJson('/api/v1/referrals/visitors')->json('data.visitor_token');

        $forged = [
            str_repeat('a', 43),                       // the right shape, never issued
            substr((string) $clicked, 0, -1).'x',      // one character off a real token
            $unused,                                   // issued, but never clicked a link
            '../../etc/passwd', "' OR 1=1 --",          // junk is not an error either
        ];
        foreach ($forged as $i => $token) {
            $this->addToCart($this->customer, $p, 1);
            $this->place($this->customer, ['visitor_token' => $token])->assertCreated();
            $this->assertNull(OrderItem::query()->latest('id')->value('referral_attribution_id'), "token #{$i} attributed");
        }
        // The marketer cannot be named by the customer either.
        $this->addToCart($this->customer, $p, 1);
        $this->place($this->customer, ['reseller_id' => $link->reseller_profile_id, 'referral_link_id' => $link->id, 'link_code' => $link->short_code])->assertCreated();
        $this->assertNull(OrderItem::query()->latest('id')->value('referral_attribution_id'));
    }

    public function test_prompt_11_marketer_buying_through_own_link_gets_no_attribution(): void
    {
        $p = $this->product();
        $marketer = $this->userWithRoles(['customer', 'reseller']);
        [, $link] = $this->marketerLink($p, $marketer);
        $this->visit($link, $p, $marketer);

        $this->addToCart($marketer, $p, 1);
        $this->place($marketer, [], 'self-key-00000000001')->assertCreated();
        $this->place($marketer, [], 'self-key-00000000001')->assertOk();

        $this->assertNull(OrderItem::query()->value('referral_attribution_id'));
        $this->assertSame(0, $link->refresh()->orders_count);
    }

    public function test_suspended_marketer_at_order_time_gets_no_attribution(): void
    {
        $p = $this->product();
        [$marketer, $link] = $this->marketerLink($p);
        $this->visit($link, $p, $this->customer);
        ResellerProfile::query()->where('user_id', $marketer->id)->update(['status' => 'suspended', 'suspension_reason' => 'x', 'suspended_at' => now()]);

        $this->addToCart($this->customer, $p, 1);
        $this->place($this->customer)->assertCreated();

        $this->assertNull(OrderItem::query()->value('referral_attribution_id'));
    }

    public function test_commission_snapshot_does_not_change_later(): void
    {
        $p = $this->product('10000', rate: '10');
        [, $link] = $this->marketerLink($p);
        $this->visit($link, $p, $this->customer);
        $this->addToCart($this->customer, $p, 1);
        $this->place($this->customer)->assertCreated();

        $this->asAdmin(function () use ($p) {
            app(CommissionRuleService::class)->createVersion($p, Type::Percentage, null, '50', [], null, null, $this->admin);
            app(PricingService::class)->setPrice($p, 'YER', '99000');
        });
        Address::query()->update(['address_line' => 'عنوان آخر']);

        $line = OrderItem::query()->firstOrFail();
        $this->assertSame(['1000.00', '10000.00'], [$line->commission_unit_amount, $line->unit_price]);
        $this->assertNotSame('عنوان آخر', DB::table('order_address_snapshots')->value('address_line'));
    }

    /**
     * D-164: the USD price is the YER price × the same YER→USD rate the fixed commission uses, so
     * once the rates expire the product is not sold in USD at all: no order can lack its commission.
     */
    public function test_without_a_rate_the_product_is_not_sold_so_no_order_lacks_its_commission(): void
    {
        Event::fake([CommissionAmountUnavailable::class]);
        $this->asAdmin(function () {
            app(ExchangeRateService::class)->record('YER', 'USD', '0.0018', 'x', null, now()->addDays(2));
            app(ExchangeRateService::class)->record('YER', 'SAR', '0.0067', 'x', null, now()->addDays(2));
        });
        $p = $this->product(rate: null);
        $this->asAdmin(fn () => app(CommissionRuleService::class)->createVersion($p, Type::Fixed, '500', null, [], null, null, $this->admin));
        Carbon::setTestNow(now()->addSecond());
        [, $link] = $this->marketerLink($p);
        $this->visit($link, $p, $this->customer);

        Carbon::setTestNow(now()->addDays(3)); // the rates have expired
        $this->asAdmin(fn () => app(DeliveryFeeService::class)->setFee($this->zone, 'USD', '2', null, $this->admin));
        $this->bearer($this->customer)->patchJson('/api/v1/cart', ['currency' => 'USD'])->assertOk();
        $this->addToCart($this->customer, $p, 1);
        $this->bearer($this->customer)->getJson('/api/v1/cart')->assertJsonPath('data.items.0.problem', 'price_not_available');
        $this->place($this->customer, ['currency' => 'USD'])->assertUnprocessable();

        $this->assertSame(0, OrderItem::query()->count());
        Event::assertNotDispatched(CommissionAmountUnavailable::class);
    }

    public function test_prompt_18_one_currency_per_order(): void
    {
        $p = $this->product();
        $this->addToCart($this->customer, $p, 1);

        $this->place($this->customer, ['currency' => 'SAR'])->assertUnprocessable()->assertJsonPath('code', 'CART_CURRENCY_MISMATCH');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_expected_total_mismatch_and_cod_limit(): void
    {
        $p = $this->product('15000');
        $this->addToCart($this->customer, $p, 1);

        $this->place($this->customer, ['expected_grand_total' => ['amount' => '16000', 'currency' => 'YER']])
            ->assertConflict()->assertJsonPath('code', 'ORDER_TOTAL_MISMATCH');
        $this->place($this->customer, ['expected_grand_total' => ['amount' => '16500', 'currency' => 'YER']])->assertCreated();

        $this->addToCart($this->customer, $p, 1);
        DB::table('store_settings')->where('setting_key', 'orders.cod_max_amount')->update(['value' => json_encode(['YER' => '10000'])]);
        $this->place($this->customer)->assertUnprocessable()->assertJsonPath('code', 'COD_LIMIT_EXCEEDED');
        $this->place($this->customer, ['payment_method' => 'wallet_transfer'])->assertUnprocessable()->assertJsonPath('code', 'PAYMENT_METHOD_NOT_AVAILABLE'); // no active wallet
    }

    public function test_stock_shortage_rolls_back_the_whole_order(): void
    {
        $a = $this->product(stock: 5);
        $b = $this->product(stock: 1);
        $this->addToCart($this->customer, $a, 2);
        $this->addToCart($this->customer, $b, 1);
        $this->asAdmin(fn () => app(StockService::class)->adjust($b, $this->warehouse, -1, 'sold elsewhere'));

        $this->place($this->customer)->assertConflict()->assertJsonPath('code', 'INSUFFICIENT_STOCK');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, StockReservation::query()->count());
        $this->assertSame(2, DB::table('cart_items')->count(), 'cart kept');
    }

    /**
     * P26 failure case: the database fails in the middle of checkout, after stock was reserved and lines were
     * written. Everything rolls back: no order, no orphan reservation, stock and cart as they were, and the same
     * Idempotency-Key works once the database is back.
     */
    public function test_p26_a_database_failure_mid_checkout_leaves_no_orphan_reservation(): void
    {
        $a = $this->product(stock: 5);
        $b = $this->product(stock: 5);
        $this->addToCart($this->customer, $a, 2);
        $this->addToCart($this->customer, $b, 1);
        $available = fn (Product $p) => (int) DB::table('product_stock')->where('product_id', $p->id)->sum(DB::raw('quantity_on_hand - quantity_reserved'));

        // The second line's insert fails, as a dropped connection would.
        $lines = 0;
        OrderItem::creating(function () use (&$lines) {
            if (++$lines === 2) {
                throw new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            }
        });
        $this->place($this->customer, [], 'db-failure-key-0001')->assertStatus(500);

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, OrderItem::query()->count());
        $this->assertSame(0, StockReservation::query()->count(), 'no orphan reservation');
        $this->assertSame(5, $available($a));
        $this->assertSame(5, $available($b));
        $this->assertSame(2, DB::table('cart_items')->count(), 'cart kept');

        // The database is back: the same key places the order once.
        OrderItem::flushEventListeners();
        $this->place($this->customer, [], 'db-failure-key-0001')->assertCreated();
        $this->place($this->customer, [], 'db-failure-key-0001')->assertOk(); // a replay returns the same order
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(3, $available($a));
    }

    public function test_another_customers_address_is_not_found(): void
    {
        $p = $this->product();
        $this->addToCart($this->customer, $p, 1);
        $foreign = $this->address($this->customer());

        $this->app['auth']->forgetGuards();
        $this->bearer($this->customer)->postJson('/api/v1/orders', ['address_id' => $foreign->id, 'payment_method' => 'cod', 'currency' => 'YER'], ['Idempotency-Key' => 'foreign-address-0001'])
            ->assertNotFound();
    }
}
