<?php

namespace Tests\Feature\Cart;

use App\Models\User;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\PricingService;
use Modules\Currency\Services\ExchangeRateService;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Settings\Models\StoreSetting;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Services\DeliveryFeeService;
use Modules\Users\Models\Address;
use Tests\Feature\Auth\AuthTestCase;

/** P13 batch 1: cart (one currency, D-28), server-side pricing and the checkout quote (D-29, D-32, D-33, D-91). */
class CartAndQuoteTest extends AuthTestCase
{
    private User $customer;

    private User $admin;

    private DeliveryZone $zone;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWithRoles(['system_admin']);
        $this->customer = $this->customer(['preferred_currency' => 'YER']);
        $this->warehouse = Warehouse::factory()->create(['priority' => 1, 'is_active' => true]);
        $this->zone = DeliveryZone::factory()->create(['city' => 'صنعاء', 'area' => 'حدة', 'is_active' => true]);

        $this->actingAs($this->admin);
        app(DeliveryFeeService::class)->setFee($this->zone, 'YER', '1500', null, $this->admin);
        app(DeliveryFeeService::class)->setFee($this->zone, 'SAR', '10', null, $this->admin);
        $this->app['auth']->forgetGuards();
    }

    /** @param  array<string, string>  $prices */
    private function product(array $prices = ['YER' => '15000'], int $stock = 10): Product
    {
        $p = Product::factory()->create(['status' => ProductStatus::Active, 'category_id' => Category::factory()->create()->id]);
        ProductTranslation::factory()->create(['product_id' => $p->id, 'locale' => 'ar', 'name' => 'منتج']);
        $this->actingAs($this->admin);
        foreach ($prices as $currency => $amount) {
            app(PricingService::class)->setPrice($p, $currency, $amount);
        }
        if ($stock > 0) {
            app(StockService::class)->receive($p, $this->warehouse, $stock);
        }
        $this->app['auth']->forgetGuards();

        return $p;
    }

    private function address(?User $user = null): Address
    {
        return Address::factory()->create(['user_id' => ($user ?? $this->customer)->id, 'delivery_zone_id' => $this->zone->id, 'is_active' => true]);
    }

    public function test_cart_holds_items_and_prices_them_on_the_server(): void
    {
        $a = $this->product(['YER' => '15000']);
        $b = $this->product(['YER' => '2500']);

        $this->bearer($this->customer)->putJson("/api/v1/cart/items/{$a->public_id}", ['quantity' => 2, 'unit_price' => '1', 'reseller_id' => 'X'])->assertOk();
        $this->bearer($this->customer)->putJson("/api/v1/cart/items/{$b->public_id}", ['quantity' => 3])->assertOk()
            ->assertJsonPath('data.currency', 'YER')
            ->assertJsonPath('data.items.0.line_total', ['amount' => '30000', 'currency' => 'YER'])
            ->assertJsonPath('data.items.1.unit_price', ['amount' => '2500', 'currency' => 'YER'])
            ->assertJsonPath('data.items_subtotal', ['amount' => '37500', 'currency' => 'YER'])
            ->assertJsonPath('data.items_count', 5)
            ->assertJsonPath('data.can_checkout', true);

        // Setting the quantity again replaces it; 0 removes the item.
        $this->bearer($this->customer)->putJson("/api/v1/cart/items/{$a->public_id}", ['quantity' => 1])->assertJsonPath('data.items.0.quantity', 1);
        $this->bearer($this->customer)->putJson("/api/v1/cart/items/{$a->public_id}", ['quantity' => 0])->assertJsonCount(1, 'data.items');
        $this->bearer($this->customer)->deleteJson("/api/v1/cart/items/{$b->public_id}")->assertJsonCount(0, 'data.items')->assertJsonPath('data.can_checkout', false);
    }

    public function test_one_currency_per_cart_and_missing_prices_are_flagged(): void
    {
        // D-164: SAR is computed from YER; a price that rounds to zero is not sold (5000 × 0.0001 = 0.5 → 1, 4000 × 0.0001 = 0.4 → 0).
        $this->actingAs($this->admin);
        app(ExchangeRateService::class)->record('YER', 'SAR', '0.0001', 'x', null, now()->addDays(30));
        $this->app['auth']->forgetGuards();
        $both = $this->product(['YER' => '995000']); // 99.5 → 100
        $yerOnly = $this->product(['YER' => '4000']);
        $this->bearer($this->customer)->putJson("/api/v1/cart/items/{$both->public_id}", ['quantity' => 1])->assertOk();
        $this->bearer($this->customer)->putJson("/api/v1/cart/items/{$yerOnly->public_id}", ['quantity' => 1])->assertOk();

        $this->bearer($this->customer)->patchJson('/api/v1/cart', ['currency' => 'SAR'])->assertOk()
            ->assertJsonPath('data.currency', 'SAR')
            ->assertJsonPath('data.items.0.unit_price', ['amount' => '100.00', 'currency' => 'SAR'])
            ->assertJsonPath('data.items.1.problem', 'price_not_available')
            ->assertJsonPath('data.items_subtotal', ['amount' => '100.00', 'currency' => 'SAR'])
            ->assertJsonPath('data.can_checkout', false);

        $this->bearer($this->customer)->postJson('/api/v1/checkout/quote', ['address_id' => $this->address()->id])
            ->assertUnprocessable()->assertJsonPath('code', 'PRICE_NOT_AVAILABLE');
        $this->bearer($this->customer)->patchJson('/api/v1/cart', ['currency' => 'EUR'])->assertUnprocessable();
    }

    public function test_stock_and_inactive_products(): void
    {
        $few = $this->product(stock: 2);
        $this->bearer($this->customer)->putJson("/api/v1/cart/items/{$few->public_id}", ['quantity' => 3])->assertConflict()->assertJsonPath('code', 'INSUFFICIENT_STOCK');
        $this->bearer($this->customer)->putJson("/api/v1/cart/items/{$few->public_id}", ['quantity' => 101])->assertUnprocessable();

        $draft = $this->product();
        $draft->forceFill(['status' => ProductStatus::Draft])->save();
        $this->bearer($this->customer)->putJson("/api/v1/cart/items/{$draft->public_id}", ['quantity' => 1])->assertUnprocessable()->assertJsonPath('code', 'PRODUCT_NOT_AVAILABLE');

        // A product deactivated after it was added is flagged, not silently dropped.
        $this->bearer($this->customer)->putJson("/api/v1/cart/items/{$few->public_id}", ['quantity' => 2])->assertOk();
        $few->forceFill(['status' => ProductStatus::Inactive])->save();
        $this->bearer($this->customer)->getJson('/api/v1/cart')->assertJsonPath('data.items.0.problem', 'product_not_available');
    }

    public function test_quote_computes_goods_delivery_and_total(): void
    {
        $p = $this->product(['YER' => '15000']);
        $this->bearer($this->customer)->putJson("/api/v1/cart/items/{$p->public_id}", ['quantity' => 2])->assertOk();

        $this->bearer($this->customer)->postJson('/api/v1/checkout/quote', ['address_id' => $this->address()->id, 'grand_total' => '1'])
            ->assertOk()
            ->assertJsonPath('data.items_subtotal', ['amount' => '30000', 'currency' => 'YER'])
            ->assertJsonPath('data.discount_amount', ['amount' => '0', 'currency' => 'YER'])
            ->assertJsonPath('data.delivery_fee', ['amount' => '1500', 'currency' => 'YER'])
            ->assertJsonPath('data.grand_total', ['amount' => '31500', 'currency' => 'YER'])
            ->assertJsonPath('data.payment_methods', ['cod' => true, 'wallet_transfer' => false]);
    }

    public function test_quote_needs_an_own_address_in_a_zone_with_a_fee(): void
    {
        $p = $this->product();
        $this->bearer($this->customer)->putJson("/api/v1/cart/items/{$p->public_id}", ['quantity' => 1])->assertOk();

        $this->bearer($this->customer)->postJson('/api/v1/checkout/quote', ['address_id' => $this->address($this->customer())->id])->assertNotFound();

        $noFee = DeliveryZone::factory()->create(['is_active' => true]);
        $address = Address::factory()->create(['user_id' => $this->customer->id, 'delivery_zone_id' => $noFee->id, 'is_active' => true]);
        $this->bearer($this->customer)->postJson('/api/v1/checkout/quote', ['address_id' => $address->id])
            ->assertUnprocessable()->assertJsonPath('code', 'DELIVERY_ZONE_NOT_SUPPORTED');

        $this->zone->forceFill(['is_active' => false])->save();
        $this->bearer($this->customer)->postJson('/api/v1/checkout/quote', ['address_id' => $this->address()->id])
            ->assertJsonPath('code', 'DELIVERY_ZONE_NOT_SUPPORTED');
    }

    public function test_cod_limit_per_currency_when_set(): void
    {
        $p = $this->product(['YER' => '15000']);
        $this->bearer($this->customer)->putJson("/api/v1/cart/items/{$p->public_id}", ['quantity' => 2])->assertOk();
        StoreSetting::query()->whereKey('orders.cod_max_amount')->update(['value' => json_encode(['YER' => '20000'])]);

        $this->bearer($this->customer)->postJson('/api/v1/checkout/quote', ['address_id' => $this->address()->id])
            ->assertJsonPath('data.payment_methods.cod', false);
    }

    public function test_empty_cart_and_staff_or_guests(): void
    {
        $this->bearer($this->customer)->postJson('/api/v1/checkout/quote', ['address_id' => $this->address()->id])
            ->assertUnprocessable()->assertJsonValidationErrors('cart', 'errors');

        $this->app['auth']->forgetGuards();
        $this->withoutToken()->getJson('/api/v1/cart')->assertUnauthorized();
        $this->bearer($this->userWithRoles(['orders_officer']))->getJson('/api/v1/cart')->assertForbidden();
    }
}
