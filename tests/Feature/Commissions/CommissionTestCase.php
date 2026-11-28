<?php

namespace Tests\Feature\Commissions;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\PricingService;
use Modules\Commissions\Models\Commission;
use Modules\Currency\Services\ExchangeRateService;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\CheckoutService;
use Modules\Orders\Services\OrderStateMachine;
use Modules\Payments\Models\PaymentTransferAttempt;
use Modules\Payments\Services\ReceivingWalletService;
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
use Modules\Wallet\Services\LedgerService;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Shared setup for P16: a marketer with links for two products with fixed commissions per unit
 * (pot 300 YER, pan 700 YER, the prompt-10 example), and helpers to place, pay and deliver orders.
 */
abstract class CommissionTestCase extends AuthTestCase
{
    protected const ORIGIN = ['Origin' => 'http://localhost:3000'];

    protected const UA = ['User-Agent' => 'Dart/3.14 (dart:io)'];

    protected User $admin;

    protected User $customer;

    protected User $marketer;

    protected ResellerProfile $profile;

    protected Product $pot;

    protected Product $pan;

    /** @var array<int, ReferralLink> product id => link */
    protected array $links = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRoles(['system_admin']);
        $this->customer = $this->customer(['preferred_currency' => 'YER']);

        $this->actingAs($this->admin);
        app(ExchangeRateService::class)->record('YER', 'USD', '0.0018', 'x', null, now()->addDays(30));
        app(ExchangeRateService::class)->record('YER', 'SAR', '0.0067', 'x', null, now()->addDays(30));
        $warehouse = Warehouse::factory()->create(['priority' => 1, 'is_active' => true]);
        foreach (['pot' => ['10000', '300'], 'pan' => ['20000', '700']] as $name => [$price, $commission]) {
            $p = Product::factory()->create(['status' => ProductStatus::Active, 'is_marketable' => true, 'category_id' => Category::factory()->create()->id]);
            ProductTranslation::factory()->create(['product_id' => $p->id, 'locale' => 'ar', 'name' => $name]);
            app(PricingService::class)->setPrice($p, 'YER', $price);
            // D-164: the SAR price is computed: 10000 × 0.0067 = 67, 20000 × 0.0067 = 134.
            app(StockService::class)->receive($p, $warehouse, 50);
            app(CommissionRuleService::class)->createVersion($p, Type::Fixed, $commission, null, [], null, null, $this->admin);
            $this->{$name} = $p;
        }
        $this->app['auth']->forgetGuards();
        $this->travel(1)->seconds();

        $this->marketer = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $this->marketer->id, 'status' => ResellerApplicationStatus::Approved]);
        $this->profile = ResellerProfile::factory()->create(['user_id' => $this->marketer->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);
        foreach ([$this->pot, $this->pan] as $p) {
            $this->links[$p->id] = app(ReferralLinkService::class)->linkFor($this->profile, $p);
        }
    }

    /** P16 acceptance: after every commission test the ledger, the wallet cache and the commissions agree. */
    protected function tearDown(): void
    {
        if ($this->status()->isSuccess()) {
            $this->artisan('wallets:reconcile')->expectsOutput('Wallets reconciled: no differences.')->assertSuccessful();
        }

        parent::tearDown();
    }

    /**
     * Places an order through the marketer's links (one visit per product), delivery fee 1000.
     *
     * @param  array<int, int>  $lines  product id => quantity
     */
    protected function order(array $lines, OrderPaymentMethod $method = OrderPaymentMethod::Cod, ?User $buyer = null, string $currency = 'YER', bool $viaLinks = true): Order
    {
        $buyer ??= $this->customer;
        $zone = DeliveryZone::factory()->create(['is_active' => true]);
        $this->actingAs($this->admin);
        app(DeliveryFeeService::class)->setFee($zone, $currency, $currency === 'YER' ? '1000' : '5', null, $this->admin);
        if ($method === OrderPaymentMethod::WalletTransfer && ! DB::table('payment_receiving_wallet_currencies')->where('currency', $currency)->exists()) {
            app(ReceivingWalletService::class)->create(['wallet_type' => 'w-'.$currency, 'wallet_number' => '7770'.random_int(10000, 99999), 'holder_name' => 'سوقنا'], [$currency], $this->admin);
        }
        $this->app['auth']->forgetGuards();

        $cart = DB::table('carts')->where('user_id', $buyer->id)->value('id');
        if ($cart === null) {
            $cart = DB::table('carts')->insertGetId(['user_id' => $buyer->id, 'currency' => $currency, 'created_at' => now()]);
        } else {
            DB::table('carts')->where('id', $cart)->update(['currency' => $currency]);
        }
        foreach ($lines as $productId => $quantity) {
            if ($viaLinks) {
                $this->app['auth']->forgetGuards();
                $this->bearer($buyer)->postJson('/api/v1/referrals/visits', ['link_code' => $this->links[$productId]->short_code, 'product_id' => Product::query()->findOrFail($productId)->public_id], self::UA)->assertOk();
            }
            DB::table('cart_items')->insert(['cart_id' => $cart, 'product_id' => $productId, 'quantity' => $quantity, 'created_at' => now()]);
        }
        $address = Address::factory()->create(['user_id' => $buyer->id, 'delivery_zone_id' => $zone->id, 'is_active' => true]);
        $this->app['auth']->forgetGuards();

        return app(CheckoutService::class)->place($buyer, $address->load('deliveryZone'), $method, $currency, 'k-'.uniqid('', true), null, null)['order'];
    }

    protected function ship(Order $order): void
    {
        foreach ([OrderStatus::Preparing, OrderStatus::Shipped] as $to) {
            app(OrderStateMachine::class)->transition($order, $to, $this->admin);
        }
    }

    /** COD: ship and record the collection (pays and delivers, D-107). */
    protected function collect(Order $order): Order
    {
        $this->ship($order);
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cod-collection", ['amount' => $this->amount($order)], self::ORIGIN + ['Idempotency-Key' => 'cc-'.uniqid('', true)])->assertOk();
        $this->app['auth']->forgetGuards();

        return $order->refresh();
    }

    /** Wallet transfer: submit and verify (OrderPaid, D-113). */
    protected function verifyTransfer(Order $order): Order
    {
        Storage::fake('local');
        $wallet = (int) DB::table('payment_receiving_wallet_currencies')->where('currency', $order->currency)->value('wallet_id');
        $this->app['auth']->forgetGuards();
        $this->bearer(User::query()->findOrFail($order->user_id))->post("/api/v1/orders/{$order->public_id}/payment/transfer-attempts",
            ['wallet_id' => $wallet, 'reference_number' => 'TRX-'.random_int(1000, 9999), 'proof' => UploadedFile::fake()->image('p.png')], ['Accept' => 'application/json'])->assertCreated();
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $attempt = (string) PaymentTransferAttempt::query()->orderByDesc('id')->value('public_id');
        $this->postJson("/api/v1/admin/payment-transfers/{$attempt}/verify", ['received_amount' => $this->amount($order)], self::ORIGIN)->assertOk();
        $this->app['auth']->forgetGuards();

        return $order->refresh();
    }

    /** The order total written with its currency's decimals (YER none). */
    protected function amount(Order $order): string
    {
        return bcadd((string) $order->grand_total, '0', (int) DB::table('currencies')->where('code', $order->currency)->value('decimal_places'));
    }

    /** @return Collection<int, Commission> */
    protected function commissions(Order $order): Collection
    {
        return Commission::query()->whereIn('order_item_id', DB::table('order_items')->where('order_id', $order->id)->pluck('id'))->orderBy('id')->get();
    }

    /** @return array<string, string> */
    protected function wallet(string $currency = 'YER'): array
    {
        $w = app(LedgerService::class)->walletOf($this->profile->id, $currency);

        return $w === null ? [] : ['pending' => (string) $w->pending_balance, 'approved' => (string) $w->approved_balance, 'available' => (string) $w->available_balance, 'reserved' => (string) $w->reserved_balance];
    }
}
