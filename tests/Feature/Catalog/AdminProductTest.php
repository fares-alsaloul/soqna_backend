<?php

namespace Tests\Feature\Catalog;

use Illuminate\Support\Facades\DB;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductImage;
use Modules\Catalog\Models\ProductPrice;
use Tests\Feature\Auth\AuthTestCase;
use Tests\Support\CatalogFixtures;

/** P09 batch 2: admin products, translations, status, archive and prices. */
class AdminProductTest extends AuthTestCase
{
    use CatalogFixtures;

    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = Category::factory()->create();
    }

    private function manager(): static
    {
        return $this->actingAsStaff($this->userWithRoles(['products_manager']));
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'sku' => 'KT-001',
            'barcode' => '6281000000011',
            'slug' => 'steel-pot-24',
            'category_id' => $this->category->id,
            'translations' => [
                'ar' => ['name' => 'قدر ستانلس 24', 'short_description' => 'قدر متين'],
                'en' => ['name' => 'Steel pot 24'],
            ],
        ], $overrides);
    }

    private function createProduct(): string
    {
        return $this->manager()->postJson('/api/v1/admin/products', $this->payload(), self::ORIGIN)->assertCreated()->json('data.id');
    }

    public function test_manager_creates_a_draft_product(): void
    {
        $this->manager()->postJson('/api/v1/admin/products', $this->payload(), self::ORIGIN)
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.is_marketable', false)
            ->assertJsonPath('data.barcode', '6281000000011')
            ->assertJsonPath('data.translations.ar.name', 'قدر ستانلس 24');

        $this->assertDatabaseHas('audit_logs', ['action' => 'products.created']);
    }

    public function test_arabic_is_required_and_sku_barcode_slug_are_unique(): void
    {
        $this->manager()->postJson('/api/v1/admin/products', $this->payload(['translations' => ['en' => ['name' => 'x']]]), self::ORIGIN)
            ->assertUnprocessable()->assertJsonValidationErrors('translations.ar', 'errors');

        Product::factory()->create(['sku' => 'KT-001', 'barcode' => '6281000000011', 'slug' => 'steel-pot-24']);

        $this->postJson('/api/v1/admin/products', $this->payload(), self::ORIGIN)
            ->assertUnprocessable()->assertJsonValidationErrors(['sku', 'barcode', 'slug'], 'errors');
    }

    public function test_no_reseller_price_fields_are_accepted_or_returned(): void
    {
        $response = $this->manager()->postJson('/api/v1/admin/products', $this->payload([
            'reseller_price' => '10', 'purchase_price' => '5', 'min_resale_price' => '12',
        ]), self::ORIGIN)->assertCreated();

        foreach (['reseller_price', 'purchase_price', 'min_resale_price'] as $field) {
            $this->assertArrayNotHasKey($field, $response->json('data'));
        }
    }

    public function test_activation_needs_a_price(): void
    {
        $id = $this->createProduct();

        $this->patchJson("/api/v1/admin/products/{$id}", ['status' => 'active'], self::ORIGIN)->assertConflict();

        $this->postJson("/api/v1/admin/products/{$id}/prices", ['currency' => 'YER', 'amount' => '15000'], self::ORIGIN)->assertCreated();
        $this->patchJson("/api/v1/admin/products/{$id}", ['status' => 'active', 'is_marketable' => true], self::ORIGIN)
            ->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.is_marketable', true);
    }

    public function test_price_history_is_append_only_and_audited(): void
    {
        $id = $this->createProduct();

        $this->postJson("/api/v1/admin/products/{$id}/prices", ['currency' => 'YER', 'amount' => '15000'], self::ORIGIN)->assertCreated();
        $this->postJson("/api/v1/admin/products/{$id}/prices", ['currency' => 'YER', 'amount' => '14000', 'starts_at' => now()->addDay()->toIso8601String()], self::ORIGIN)
            ->assertCreated();
        $this->postJson("/api/v1/admin/products/{$id}/prices", ['currency' => 'YER', 'amount' => '10.5'], self::ORIGIN)->assertUnprocessable();
        // D-164: other currencies are computed from the exchange rate, never entered.
        $this->postJson("/api/v1/admin/products/{$id}/prices", ['currency' => 'SAR', 'amount' => '100'], self::ORIGIN)
            ->assertUnprocessable()->assertJsonValidationErrors('currency', 'errors');

        $this->getJson("/api/v1/admin/products/{$id}/prices", self::ORIGIN)->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame(2, ProductPrice::query()->count());
        $this->assertDatabaseCount('audit_logs', 3); // created + two prices
    }

    public function test_an_empty_code_and_link_name_are_generated(): void
    {
        $first = $this->manager()->postJson('/api/v1/admin/products', $this->payload(['sku' => null, 'slug' => null]), self::ORIGIN)
            ->assertCreated()->json('data');
        $second = $this->postJson('/api/v1/admin/products', array_diff_key($this->payload(), ['sku' => 1, 'slug' => 1, 'barcode' => 1]), self::ORIGIN)
            ->assertCreated()->json('data');

        $firstId = Product::query()->where('public_id', $first['id'])->value('id');
        $this->assertSame(sprintf('SQ-%06d', $firstId), $first['sku']);
        $this->assertSame('p-'.$firstId, $first['slug']);
        $this->assertNotSame($first['sku'], $second['sku']);
        $this->assertMatchesRegularExpression('/^SQ-\d{6}$/', $second['sku']);
    }

    public function test_admin_product_shows_stock_and_the_computed_prices(): void
    {
        $id = $this->createProduct();
        $this->postJson("/api/v1/admin/products/{$id}/prices", ['currency' => 'YER', 'amount' => '14000'], self::ORIGIN)->assertCreated();
        $this->yerRate('SAR', '0.007099000000'); // 99.386 → 99

        $this->getJson("/api/v1/admin/products/{$id}", self::ORIGIN)->assertOk()
            ->assertJsonPath('data.available_units', 0)
            ->assertJsonPath('data.price_yer', '14000')
            ->assertJsonPath('data.current_prices', [
                ['currency' => 'YER', 'amount' => '14000.00', 'regular_amount' => null],
                ['currency' => 'SAR', 'amount' => '99.00', 'regular_amount' => null],
                ['currency' => 'USD', 'amount' => null, 'regular_amount' => null],
            ]);

        $this->giveStock(Product::query()->where('public_id', $id)->firstOrFail(), 7);
        $this->getJson('/api/v1/admin/products', self::ORIGIN)->assertOk()
            ->assertJsonPath('data.0.available_units', 7)
            ->assertJsonPath('data.0.price_yer', '14000')
            ->assertJsonMissingPath('data.0.current_prices');
    }

    public function test_restock_list_shows_products_with_nothing_available_and_not_archived(): void
    {
        $this->manager();
        $out = Product::factory()->create(['status' => ProductStatus::Active]);
        $draftOut = Product::factory()->create(['status' => ProductStatus::Draft]);
        Product::factory()->create(['status' => ProductStatus::Archived]);
        $stocked = Product::factory()->create(['status' => ProductStatus::Active]);
        $this->giveStock($stocked, 3);

        $ids = collect($this->getJson('/api/v1/admin/products?stock=out', self::ORIGIN)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$out->public_id, $draftOut->public_id])->sort()->values()->all(), $ids);

        $this->getJson('/api/v1/admin/products?stock=in', self::ORIGIN)->assertUnprocessable();
    }

    public function test_the_list_shows_the_main_image_thumb_without_a_query_per_product(): void
    {
        $this->manager();
        $with = Product::factory()->create();
        ProductImage::factory()->create(['product_id' => $with->id, 'path' => 'products/x/abc.webp', 'is_primary' => true]);
        Product::factory()->count(3)->create();

        DB::enableQueryLog();
        $rows = collect($this->getJson('/api/v1/admin/products', self::ORIGIN)->assertOk()->json('data'))->keyBy('id');
        $queries = count(DB::getQueryLog());

        $this->assertStringEndsWith('products/x/abc_thumb.webp', (string) $rows[$with->public_id]['image_url']);
        $this->assertSame(3, $rows->whereNull('image_url')->count());
        $this->assertLessThan(15, $queries);
    }

    public function test_archive_makes_the_product_read_only_until_restored(): void
    {
        $id = $this->createProduct();

        $this->postJson("/api/v1/admin/products/{$id}/archive", [], self::ORIGIN)->assertOk()->assertJsonPath('data.status', 'archived');
        $this->patchJson("/api/v1/admin/products/{$id}", ['sku' => 'NEW'], self::ORIGIN)->assertConflict();
        $this->postJson("/api/v1/admin/products/{$id}/prices", ['currency' => 'USD', 'amount' => '1'], self::ORIGIN)->assertConflict();
        $this->patchJson("/api/v1/admin/products/{$id}", ['status' => 'archived'], self::ORIGIN)->assertUnprocessable();

        $this->postJson("/api/v1/admin/products/{$id}/restore", [], self::ORIGIN)->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->assertSame(ProductStatus::Inactive, Product::query()->where('public_id', $id)->first()?->status);
    }

    public function test_list_filters_and_search(): void
    {
        $this->createProduct();
        Product::factory()->count(2)->create(['status' => ProductStatus::Inactive]);

        $this->getJson('/api/v1/admin/products', self::ORIGIN)->assertOk()->assertJsonPath('meta.total', 3);
        $this->getJson('/api/v1/admin/products?status=draft', self::ORIGIN)->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/admin/products?q=ستانلس', self::ORIGIN)->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/admin/products?q=KT-', self::ORIGIN)->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/admin/products?q=%25', self::ORIGIN)->assertJsonPath('meta.total', 0);
    }

    public function test_reseller_cannot_change_products_or_prices(): void
    {
        $product = Product::factory()->create();

        $reseller = $this->userWithRoles(['reseller']);
        $this->bearer($reseller)->patchJson("/api/v1/admin/products/{$product->public_id}", ['sku' => 'X'])->assertForbidden();
        $this->bearer($reseller)->postJson("/api/v1/admin/products/{$product->public_id}/prices", ['currency' => 'YER', 'amount' => '1'])->assertForbidden();
        $this->bearer($reseller)->postJson('/api/v1/admin/products', $this->payload())->assertForbidden();

        $this->assertSame(0, ProductPrice::query()->count());
    }

    public function test_finance_staff_cannot_change_products(): void
    {
        $product = Product::factory()->create();

        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $this->patchJson("/api/v1/admin/products/{$product->public_id}", ['sku' => 'X'], self::ORIGIN)
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->postJson("/api/v1/admin/products/{$product->public_id}/prices", ['currency' => 'YER', 'amount' => '1'], self::ORIGIN)
            ->assertForbidden();
    }

    public function test_warehouse_staff_can_view_but_not_edit(): void
    {
        $product = Product::factory()->create();

        $this->actingAsStaff($this->userWithRoles(['warehouse_staff']));
        $this->getJson("/api/v1/admin/products/{$product->public_id}", self::ORIGIN)->assertOk();
        $this->postJson("/api/v1/admin/products/{$product->public_id}/archive", [], self::ORIGIN)->assertForbidden();
    }
}
