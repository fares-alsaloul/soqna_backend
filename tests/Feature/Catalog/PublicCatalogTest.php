<?php

namespace Tests\Feature\Catalog;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Category;
use Modules\Catalog\Models\CategoryTranslation;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductImage;
use Modules\Catalog\Models\ProductPrice;
use Modules\Catalog\Models\ProductTranslation;
use Tests\Feature\Auth\AuthTestCase;
use Tests\Support\CatalogFixtures;

/** P09 batch 4: public catalog API and favorites. */
class PublicCatalogTest extends AuthTestCase
{
    use CatalogFixtures;

    private Category $kitchen;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->kitchen = $this->category('kitchen', 'مطبخ', 'Kitchen');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function category(string $slug, string $ar, ?string $en = null, ?int $parent = null, bool $active = true): Category
    {
        $c = Category::factory()->create(['slug' => $slug, 'parent_id' => $parent, 'is_active' => $active]);
        CategoryTranslation::factory()->create(['category_id' => $c->id, 'locale' => 'ar', 'name' => $ar]);
        if ($en !== null) {
            CategoryTranslation::factory()->create(['category_id' => $c->id, 'locale' => 'en', 'name' => $en]);
        }

        return $c;
    }

    /** @param  array<string, string>  $prices */
    private function product(string $ar, array $prices = ['YER' => '15000'], ?string $en = null, ?Category $category = null, ProductStatus $status = ProductStatus::Active, int $stock = 10): Product
    {
        $p = Product::factory()->create(['category_id' => ($category ?? $this->kitchen)->id, 'status' => $status, 'is_marketable' => true]);
        ProductTranslation::factory()->create(['product_id' => $p->id, 'locale' => 'ar', 'name' => $ar, 'short_description' => null, 'description' => 'وصف']);
        if ($en !== null) {
            ProductTranslation::factory()->create(['product_id' => $p->id, 'locale' => 'en', 'name' => $en, 'short_description' => null, 'description' => 'Desc']);
        }
        foreach ($prices as $currency => $amount) {
            ProductPrice::factory()->create(['product_id' => $p->id, 'currency' => $currency, 'amount' => $amount, 'starts_at' => now()->subDay()]);
        }
        if ($stock > 0) {
            $this->giveStock($p, $stock);
        }

        return $p;
    }

    public function test_public_json_has_no_admin_fields(): void
    {
        $p = $this->product('قدر', en: 'Pot');
        ProductImage::factory()->create(['product_id' => $p->id, 'is_primary' => true]);

        $forbidden = ['sku', 'barcode', 'status', 'is_marketable', 'created_by', 'created_at', 'updated_at', 'category_id', 'translations', 'path', 'sort_order'];

        $list = $this->getJson('/api/v1/products')->assertOk()->json('data.0');
        $detail = $this->getJson("/api/v1/products/{$p->slug}")->assertOk()->json('data');
        $category = $this->getJson('/api/v1/categories')->assertOk()->json('data.0');

        foreach ([$list, $detail, $category] as $payload) {
            foreach ($forbidden as $field) {
                $this->assertArrayNotHasKey($field, $payload, "public payload exposes {$field}");
            }
        }
        $this->assertSame(['id', 'slug', 'name', 'short_description', 'image_url', 'price', 'compare_at_price', 'discount_percent', 'availability', 'rating'], array_keys($list));
        $this->assertStringNotContainsString((string) $p->sku, (string) json_encode([$list, $detail]));
    }

    public function test_price_always_has_its_currency_and_follows_currency_decimals(): void
    {
        $p = $this->product('قدر', ['YER' => '15000']);
        $this->yerRate('SAR', '0.006700000000'); // 15000 × 0.0067 = 100.5 → 101 (D-164, half-up to whole units)

        $this->getJson('/api/v1/products')->assertJsonPath('data.0.price', ['amount' => '15000', 'currency' => 'YER']);
        $this->getJson('/api/v1/products?currency=SAR')->assertJsonPath('data.0.price', ['amount' => '101.00', 'currency' => 'SAR']);
        $this->getJson("/api/v1/products/{$p->slug}?currency=SAR")->assertJsonPath('data.price.currency', 'SAR');
        $this->getJson('/api/v1/products?currency=EUR')->assertUnprocessable();
    }

    public function test_product_without_price_in_currency_is_not_sold_in_it(): void
    {
        $p = $this->product('قدر', ['YER' => '15000']);

        $this->getJson('/api/v1/products?currency=USD')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/products/{$p->slug}?currency=USD")
            ->assertOk()
            ->assertJsonPath('data.price', null)
            ->assertJsonPath('data.is_purchasable', false);
    }

    public function test_other_currencies_follow_the_yer_price_and_the_exchange_rate(): void
    {
        $p = $this->product('قدر', ['YER' => '14000']);
        // A manual SAR price from before D-164 is no longer used.
        ProductPrice::factory()->create(['product_id' => $p->id, 'currency' => 'SAR', 'amount' => '999', 'starts_at' => now()->subDay()]);
        $this->getJson('/api/v1/products?currency=SAR')->assertOk()->assertJsonCount(0, 'data');

        $rate = $this->yerRate('SAR', '0.007099000000'); // 99.386 → 99
        $this->getJson('/api/v1/products?currency=SAR')->assertJsonPath('data.0.price.amount', '99.00');
        $this->getJson("/api/v1/products/{$p->slug}?currency=SAR")->assertJsonPath('data.price.amount', '99.00');

        // A new rate changes the price at once; the cart and checkout read the same price.
        $this->yerRate('SAR', '0.007142857143', now()); // 100.000… → 100
        $this->getJson('/api/v1/products?currency=SAR')->assertJsonPath('data.0.price.amount', '100.00');

        // No rate in force: not sold in SAR.
        Carbon::setTestNow(now()->addDays(31));
        $this->getJson('/api/v1/products?currency=SAR')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/products')->assertJsonPath('data.0.price.amount', '14000');
        $this->assertNotNull($rate->id);
    }

    public function test_a_product_with_no_stock_is_hidden_and_comes_back_with_stock(): void
    {
        $p = $this->product('قدر', stock: 0);

        $this->getJson('/api/v1/products')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/products/{$p->slug}")->assertNotFound();

        $this->giveStock($p, 1);
        $this->getJson('/api/v1/products')->assertJsonCount(1, 'data');

        // Everything reserved (an order in progress) counts as no stock.
        DB::table('product_stock')->where('product_id', $p->id)->update(['quantity_reserved' => 1]);
        $this->getJson('/api/v1/products')->assertJsonCount(0, 'data');
    }

    public function test_scheduled_price_is_not_shown_before_it_starts(): void
    {
        $p = $this->product('قدر', ['YER' => '15000']);
        ProductPrice::factory()->create(['product_id' => $p->id, 'currency' => 'YER', 'amount' => '12000', 'starts_at' => now()->addDay()]);

        $this->getJson('/api/v1/products')->assertJsonPath('data.0.price.amount', '15000');
        Carbon::setTestNow(now()->addDays(2));
        $this->getJson('/api/v1/products')->assertJsonPath('data.0.price.amount', '12000');
    }

    public function test_user_currency_is_the_default(): void
    {
        $this->product('قدر', ['YER' => '15000']);
        $this->yerRate('USD', '0.002000000000');
        $user = $this->customer(['preferred_currency' => 'USD']);

        $this->bearer($user)->getJson('/api/v1/products')->assertJsonPath('data.0.price.currency', 'USD');
    }

    public function test_translation_follows_accept_language_with_arabic_fallback(): void
    {
        $both = $this->product('قدر', en: 'Pot');
        $arOnly = $this->product('مقلاة');

        $this->getJson("/api/v1/products/{$both->slug}", ['Accept-Language' => 'en'])->assertJsonPath('data.name', 'Pot');
        // Unsupported language: Arabic, the default (the test client always sends an Accept-Language header).
        $this->getJson("/api/v1/products/{$both->slug}", ['Accept-Language' => 'fr'])->assertJsonPath('data.name', 'قدر');
        $this->getJson("/api/v1/products/{$both->slug}", ['Accept-Language' => 'ar'])->assertJsonPath('data.name', 'قدر');
        $this->getJson("/api/v1/products/{$arOnly->slug}", ['Accept-Language' => 'en'])->assertJsonPath('data.name', 'مقلاة');
        $this->getJson('/api/v1/categories', ['Accept-Language' => 'en'])->assertJsonPath('data.0.name', 'Kitchen');
    }

    public function test_only_active_products_in_visible_categories(): void
    {
        $hidden = $this->category('hidden', 'مخفي', active: false);
        $child = $this->category('child', 'فرعي', parent: $hidden->id);

        $this->product('ظاهر');
        $this->product('مسودة', status: ProductStatus::Draft);
        $this->product('مؤرشف', status: ProductStatus::Archived);
        $inHiddenChild = $this->product('تحت قسم معطل', category: $child);

        $this->getJson('/api/v1/products')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'ظاهر');
        $this->getJson("/api/v1/products/{$inHiddenChild->slug}")->assertNotFound();
        $this->getJson('/api/v1/categories')->assertJsonCount(1, 'data');
    }

    public function test_search_filter_sort_and_paginate(): void
    {
        $pots = $this->category('pots', 'قدور', parent: $this->kitchen->id);
        $other = $this->category('other', 'أخرى');

        $this->product('قدر صغير', ['YER' => '5000'], category: $pots);
        $this->product('قدر كبير', ['YER' => '20000'], category: $pots);
        $this->product('مكنسة', ['YER' => '9000'], category: $other);

        $this->getJson('/api/v1/products?q=قدر')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/products?q=%25')->assertJsonCount(0, 'data');
        // The parent category includes its sub-categories.
        $this->getJson("/api/v1/products?category_id={$this->kitchen->id}")->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/products?min_price=6000&max_price=10000')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'مكنسة');

        $asc = $this->getJson('/api/v1/products?sort=price_asc')->json('data.*.price.amount');
        $this->assertSame(['5000', '9000', '20000'], $asc);
        $desc = $this->getJson('/api/v1/products?sort=price_desc')->json('data.*.price.amount');
        $this->assertSame(['20000', '9000', '5000'], $desc);

        $this->getJson('/api/v1/products?per_page=2&page=2')
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2);
    }

    public function test_product_list_has_no_n_plus_one(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/products?per_page=50', ['Accept-Language' => 'en'])->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        foreach (range(1, 3) as $i) {
            $p = $this->product("منتج {$i}", en: "Product {$i}");
            ProductImage::factory()->create(['product_id' => $p->id, 'is_primary' => true]);
        }
        $few = $count();

        foreach (range(4, 15) as $i) {
            $p = $this->product("منتج {$i}", en: "Product {$i}");
            ProductImage::factory()->create(['product_id' => $p->id, 'is_primary' => true]);
        }

        $this->assertSame($few, $count());
    }

    public function test_favorites_add_list_remove_without_duplicates(): void
    {
        $p = $this->product('قدر');
        $user = $this->customer();

        $this->bearer($user)->putJson("/api/v1/me/favorites/{$p->public_id}")->assertOk();
        $this->bearer($user)->putJson("/api/v1/me/favorites/{$p->public_id}")->assertOk();
        $this->assertSame(1, DB::table('favorites')->where('user_id', $user->id)->count());

        $this->bearer($user)->getJson('/api/v1/me/favorites')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $p->public_id);

        $this->bearer($user)->deleteJson("/api/v1/me/favorites/{$p->public_id}")->assertOk();
        $this->bearer($user)->getJson('/api/v1/me/favorites')->assertJsonCount(0, 'data');
    }

    public function test_favorites_are_private_and_need_an_active_product(): void
    {
        $p = $this->product('قدر');
        $draft = $this->product('مسودة', status: ProductStatus::Draft);
        $owner = $this->customer();
        $other = $this->customer();

        $this->bearer($owner)->putJson("/api/v1/me/favorites/{$p->public_id}")->assertOk();
        $this->bearer($other)->getJson('/api/v1/me/favorites')->assertJsonCount(0, 'data');
        $this->bearer($owner)->putJson("/api/v1/me/favorites/{$draft->public_id}")->assertNotFound();
        $this->bearer($owner)->putJson('/api/v1/me/favorites/01JUNKJUNKJUNKJUNKJUNKJUNK')->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->withoutToken()->getJson('/api/v1/me/favorites')->assertUnauthorized();
    }
}
