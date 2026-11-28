<?php

namespace Tests\Feature\Catalog;

use Illuminate\Support\Carbon;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\CategoryTranslation;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductDiscount;
use Modules\Catalog\Models\ProductPrice;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Catalog\Services\PricingService;
use Modules\Referrals\Enums\ProductCommissionRuleCommissionType as Type;
use Modules\Referrals\Services\CommissionRuleResolver;
use Modules\Referrals\Services\CommissionRuleService;
use Tests\Feature\Auth\AuthTestCase;
use Tests\Support\CatalogFixtures;

/** D-165: a product discount is a lower YER price for a period; the regular price is shown struck through. */
class ProductDiscountTest extends AuthTestCase
{
    use CatalogFixtures;

    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 10:00:00');
        $category = Category::factory()->create(['is_active' => true]);
        CategoryTranslation::factory()->create(['category_id' => $category->id, 'locale' => 'ar', 'name' => 'مطبخ']);
        $this->product = Product::factory()->create(['category_id' => $category->id, 'status' => ProductStatus::Active, 'is_marketable' => true]);
        ProductTranslation::factory()->create(['product_id' => $this->product->id, 'locale' => 'ar', 'name' => 'قدر']);
        ProductPrice::factory()->create(['product_id' => $this->product->id, 'currency' => 'YER', 'amount' => '14000', 'starts_at' => now()->subDay()]);
        $this->giveStock($this->product);
        $this->yerRate('SAR', '0.007142857143'); // 140 YER = 1 SAR
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function manager(): static
    {
        return $this->actingAsStaff($this->userWithRoles(['products_manager']));
    }

    private function url(string $suffix = ''): string
    {
        return "/api/v1/admin/products/{$this->product->public_id}/discounts{$suffix}";
    }

    public function test_the_discounted_price_shows_with_the_regular_price_struck_through(): void
    {
        $this->manager()->postJson($this->url(), ['sale_amount_yer' => '12000'], self::ORIGIN)
            ->assertCreated()->assertJsonPath('data.state', 'current')->assertJsonPath('data.sale_amount_yer', '12000');
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/products')->assertOk()
            ->assertJsonPath('data.0.price', ['amount' => '12000', 'currency' => 'YER'])
            ->assertJsonPath('data.0.compare_at_price', ['amount' => '14000', 'currency' => 'YER'])
            ->assertJsonPath('data.0.discount_percent', 14);
        // Other currencies follow the rate: 12000 / 140 = 85.71 → 86, 14000 / 140 = 100.
        $this->getJson("/api/v1/products/{$this->product->slug}?currency=SAR")->assertOk()
            ->assertJsonPath('data.price', ['amount' => '86.00', 'currency' => 'SAR'])
            ->assertJsonPath('data.compare_at_price', ['amount' => '100.00', 'currency' => 'SAR'])
            ->assertJsonPath('data.discount_percent', 14);
        // The price filter and sorting use the price paid.
        $this->getJson('/api/v1/products?max_price=12500')->assertJsonCount(1, 'data');
    }

    public function test_without_a_discount_there_is_nothing_struck_through(): void
    {
        $this->getJson('/api/v1/products')->assertOk()
            ->assertJsonPath('data.0.price.amount', '14000')
            ->assertJsonPath('data.0.compare_at_price', null)
            ->assertJsonPath('data.0.discount_percent', null);
    }

    public function test_the_period_starts_and_ends_by_itself_and_stopping_restores_the_price(): void
    {
        $this->manager()->postJson($this->url(), [
            'sale_amount_yer' => '10000',
            'starts_at' => now()->addDay()->toIso8601String(),
            'ends_at' => now()->addDays(3)->toIso8601String(),
        ], self::ORIGIN)->assertCreated()->assertJsonPath('data.state', 'scheduled');

        $pricing = app(PricingService::class);
        $this->assertSame('14000.00', $pricing->effectivePrice($this->product, 'YER')?->amount);
        Carbon::setTestNow(now()->addDays(2));
        $this->assertSame('10000.00', $pricing->effectivePrice($this->product, 'YER')?->amount);
        $this->assertSame('14000.00', $pricing->regularPrice($this->product, 'YER')?->amount);
        Carbon::setTestNow(now()->addDays(2));
        $this->assertSame('14000.00', $pricing->effectivePrice($this->product, 'YER')?->amount);

        // A running one stopped by hand.
        $id = $this->postJson($this->url(), ['sale_amount_yer' => '13000'], self::ORIGIN)->assertCreated()->json('data.id');
        $this->assertSame('13000.00', $pricing->effectivePrice($this->product, 'YER')?->amount);
        $this->postJson($this->url("/{$id}/stop"), [], self::ORIGIN)->assertOk()->assertJsonPath('data.state', 'ended');
        $this->assertSame('14000.00', $pricing->effectivePrice($this->product, 'YER')?->amount);
        $this->postJson($this->url("/{$id}/stop"), [], self::ORIGIN)->assertConflict();
        $this->assertDatabaseHas('audit_logs', ['action' => 'products.discount.stopped']);
    }

    public function test_a_new_discount_replaces_the_running_one(): void
    {
        $this->manager()->postJson($this->url(), ['sale_amount_yer' => '13000'], self::ORIGIN)->assertCreated();
        $this->postJson($this->url(), ['sale_amount_yer' => '11000'], self::ORIGIN)->assertCreated();

        $this->assertSame('11000.00', app(PricingService::class)->effectivePrice($this->product, 'YER')?->amount);
        $this->assertSame(1, ProductDiscount::query()->whereNull('stopped_at')->count());
        $this->getJson($this->url(), self::ORIGIN)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.state', 'current')->assertJsonPath('data.1.state', 'ended');
    }

    public function test_invalid_discounts_are_refused(): void
    {
        $this->manager();
        $this->postJson($this->url(), ['sale_amount_yer' => '14000'], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('sale_amount_yer', 'errors');
        $this->postJson($this->url(), ['sale_amount_yer' => '99.5'], self::ORIGIN)->assertUnprocessable();
        $this->postJson($this->url(), ['sale_amount_yer' => '9000', 'starts_at' => now()->subHour()->toIso8601String()], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('starts_at', 'errors');
        $this->postJson($this->url(), ['sale_amount_yer' => '9000', 'ends_at' => now()->subHour()->toIso8601String()], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('ends_at', 'errors');

        $other = Product::factory()->create();
        $this->postJson("/api/v1/admin/products/{$other->public_id}/discounts", ['sale_amount_yer' => '100'], self::ORIGIN)->assertConflict();
        $id = $this->postJson($this->url(), ['sale_amount_yer' => '9000'], self::ORIGIN)->assertCreated()->json('data.id');
        $this->postJson("/api/v1/admin/products/{$other->public_id}/discounts/{$id}/stop", [], self::ORIGIN)->assertNotFound();
    }

    public function test_only_price_managers_change_discounts(): void
    {
        $this->actingAsStaff($this->userWithRoles(['warehouse_staff']));
        $this->postJson($this->url(), ['sale_amount_yer' => '12000'], self::ORIGIN)->assertForbidden();
    }

    public function test_cart_and_percentage_commission_use_the_discounted_price(): void
    {
        $admin = $this->userWithRoles(['system_admin']);
        $this->actingAs($admin);
        app(CommissionRuleService::class)->createVersion($this->product, Type::Percentage, null, '5', [], null, null, $admin);
        ProductDiscount::factory()->create(['product_id' => $this->product->id, 'sale_amount_yer' => '12000', 'starts_at' => now()]);
        Carbon::setTestNow(now()->addSecond());

        // D-90: (price − discount) × rate, on the price paid. 12000 × 5% = 600.
        $this->assertSame('600', app(CommissionRuleResolver::class)->activeFor($this->product, 'YER')['unit_amount']);

        $customer = $this->customer();
        $this->bearer($customer)->putJson("/api/v1/cart/items/{$this->product->public_id}", ['quantity' => 2])->assertOk()
            ->assertJsonPath('data.items.0.unit_price', ['amount' => '12000', 'currency' => 'YER'])
            ->assertJsonPath('data.items_subtotal', ['amount' => '24000', 'currency' => 'YER']);
    }
}
