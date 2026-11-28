<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use Illuminate\Support\Facades\DB;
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

/** P13 batch 4: customer, admin and marketer order views; IDOR (acceptance: last item). */
class OrderViewsTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private const UA = ['User-Agent' => 'Dart/3.14 (dart:io)'];

    private User $admin;

    private User $customer;

    private User $marketer;

    private Product $product;

    private ReferralLink $link;

    private DeliveryZone $zone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRoles(['system_admin']);
        $this->customer = $this->customer(['name' => 'العميلة سارة', 'phone' => '+967771111999', 'preferred_currency' => 'YER']);
        $this->zone = DeliveryZone::factory()->create(['is_active' => true]);
        $this->product = Product::factory()->create(['status' => ProductStatus::Active, 'is_marketable' => true, 'category_id' => Category::factory()->create()->id]);
        ProductTranslation::factory()->create(['product_id' => $this->product->id, 'locale' => 'ar', 'name' => 'قدر']);
        ProductTranslation::factory()->create(['product_id' => $this->product->id, 'locale' => 'en', 'name' => 'Pot']);

        $this->actingAs($this->admin);
        app(DeliveryFeeService::class)->setFee($this->zone, 'YER', '1000', null, $this->admin);
        app(PricingService::class)->setPrice($this->product, 'YER', '10000');
        app(StockService::class)->receive($this->product, Warehouse::factory()->create(['priority' => 1, 'is_active' => true]), 20);
        app(CommissionRuleService::class)->createVersion($this->product, Type::Percentage, null, '10', [], null, null, $this->admin);
        $this->app['auth']->forgetGuards();
        $this->travel(1)->seconds();

        $this->marketer = $this->userWithRoles(['customer', 'reseller'], ['name' => 'المسوّق علي']);
        $application = ResellerApplication::factory()->create(['user_id' => $this->marketer->id, 'status' => ResellerApplicationStatus::Approved]);
        $profile = ResellerProfile::factory()->create(['user_id' => $this->marketer->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);
        $this->link = app(ReferralLinkService::class)->linkFor($profile, $this->product);
    }

    private function order(User $buyer, int $quantity = 2, bool $viaLink = false): Order
    {
        if ($viaLink) {
            $this->app['auth']->forgetGuards();
            $this->bearer($buyer)->postJson('/api/v1/referrals/visits', ['link_code' => $this->link->short_code, 'product_id' => $this->product->public_id], self::UA)->assertOk();
        }
        $cart = DB::table('carts')->where('user_id', $buyer->id)->value('id')
            ?? DB::table('carts')->insertGetId(['user_id' => $buyer->id, 'currency' => 'YER', 'created_at' => now()]);
        DB::table('cart_items')->insert(['cart_id' => $cart, 'product_id' => $this->product->id, 'quantity' => $quantity, 'created_at' => now()]);
        $address = Address::factory()->create(['user_id' => $buyer->id, 'delivery_zone_id' => $this->zone->id, 'is_active' => true]);

        return app(CheckoutService::class)->place($buyer, $address->load('deliveryZone'), OrderPaymentMethod::Cod, 'YER', 'k-'.uniqid('', true), null, null)['order'];
    }

    public function test_customer_lists_and_reads_own_orders_only(): void
    {
        $mine = $this->order($this->customer);
        $this->order($this->customer());
        $this->app['auth']->forgetGuards();

        $this->bearer($this->customer)->getJson('/api/v1/orders')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->public_id)
            ->assertJsonPath('data.0.grand_total', ['amount' => '21000.00', 'currency' => 'YER'])
            ->assertJsonPath('data.0.items_count', 1);

        $this->bearer($this->customer)->getJson("/api/v1/orders/{$mine->public_id}")->assertOk()
            ->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonPath('data.delivery_address.city', fn ($c) => $c !== null);

        $other = Order::query()->where('id', '!=', $mine->id)->firstOrFail();
        $this->bearer($this->customer)->getJson("/api/v1/orders/{$other->public_id}")->assertNotFound();
    }

    public function test_admin_sees_the_marketer_and_commission_snapshot_and_filters_by_marketer(): void
    {
        $attributed = $this->order($this->customer, 3, viaLink: true);
        $this->order($this->customer());

        $this->actingAsStaff($this->userWithRoles(['customer_service']));
        $this->getJson('/api/v1/admin/orders', self::ORIGIN)->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson("/api/v1/admin/orders?reseller_id={$this->marketer->public_id}", self::ORIGIN)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $attributed->public_id)
            ->assertJsonPath('data.0.customer.name', 'العميلة سارة');

        $this->getJson("/api/v1/admin/orders/{$attributed->public_id}", self::ORIGIN)->assertOk()
            ->assertJsonPath('data.items.0.referral.reseller.name', 'المسوّق علي')
            ->assertJsonPath('data.items.0.referral.link_code', $this->link->short_code)
            ->assertJsonPath('data.items.0.referral.commission.type', 'percentage')
            ->assertJsonPath('data.items.0.referral.commission.unit_amount', ['amount' => '1000.00', 'currency' => 'YER'])
            ->assertJsonPath('data.history.0.to_status', 'confirmed');

        // History times are ISO 8601 with the zone, like every other timestamp.
        $at = $this->getJson("/api/v1/admin/orders/{$attributed->public_id}", self::ORIGIN)->json('data.history.0.created_at');
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $at);

        $this->getJson('/api/v1/admin/orders?status=cancelled', self::ORIGIN)->assertJsonCount(0, 'data');
    }

    public function test_marketer_sees_attributed_lines_without_customer_data(): void
    {
        $order = $this->order($this->customer, 3, viaLink: true);
        $this->order($this->customer()); // not attributed

        $this->app['auth']->forgetGuards();
        $response = $this->bearer($this->marketer)->getJson('/api/v1/referrals/attributed-orders')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.quantity', 3)
            ->assertJsonPath('data.0.status', 'awaiting_delivery')
            ->assertJsonPath('data.0.expected_commission', ['amount' => '3000.00', 'currency' => 'YER']);

        $body = (string) $response->getContent();
        foreach (['سارة', '+967771111999', $this->customer->public_id, $order->public_id, 'address', 'phone', 'grand_total'] as $private) {
            $this->assertStringNotContainsString($private, $body, "exposes {$private}");
        }

        // After cancellation: no expected commission.
        app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, $this->admin, 'x');
        $this->bearer($this->marketer)->getJson('/api/v1/referrals/attributed-orders')
            ->assertJsonPath('data.0.status', 'cancelled')->assertJsonPath('data.0.expected_commission', null);
        $this->bearer($this->marketer)->getJson('/api/v1/referrals/attributed-orders?status=awaiting_delivery')->assertJsonCount(0, 'data');
    }

    public function test_marketer_sees_no_other_marketers_lines_and_customers_are_refused(): void
    {
        $this->order($this->customer, 1, viaLink: true);
        $other = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $other->id, 'status' => ResellerApplicationStatus::Approved]);
        ResellerProfile::factory()->create(['user_id' => $other->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);

        $this->app['auth']->forgetGuards();
        $this->bearer($other)->getJson('/api/v1/referrals/attributed-orders')->assertJsonCount(0, 'data');
        $this->bearer($this->customer)->getJson('/api/v1/referrals/attributed-orders')->assertForbidden()->assertJsonPath('code', 'RESELLER_NOT_ELIGIBLE');
        $this->bearer($this->marketer)->getJson('/api/v1/admin/orders')->assertForbidden();
    }

    public function test_admin_order_views_need_orders_view(): void
    {
        $order = $this->order($this->customer);

        $this->actingAsStaff($this->userWithRoles(['products_manager']));
        $this->getJson('/api/v1/admin/orders', self::ORIGIN)->assertForbidden();
        $this->getJson("/api/v1/admin/orders/{$order->public_id}", self::ORIGIN)->assertForbidden();
    }
}
