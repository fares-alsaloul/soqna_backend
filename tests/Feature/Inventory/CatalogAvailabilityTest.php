<?php

namespace Tests\Feature\Inventory;

use Illuminate\Support\Facades\DB;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Product;
use Modules\Catalog\Models\ProductPrice;
use Modules\Catalog\Models\ProductTranslation;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Models\OrderItem;
use Tests\Feature\Auth\AuthTestCase;

/** P10 task 6: the public catalog shows in_stock / limited / out_of_stock, never the quantities. */
class CatalogAvailabilityTest extends AuthTestCase
{
    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->warehouse = Warehouse::factory()->create(['priority' => 1, 'is_active' => true]);
    }

    private function product(int $units, ?Warehouse $warehouse = null): Product
    {
        $p = Product::factory()->create(['status' => ProductStatus::Active]);
        ProductTranslation::factory()->create(['product_id' => $p->id, 'locale' => 'ar', 'name' => 'منتج']);
        ProductPrice::factory()->create(['product_id' => $p->id, 'currency' => 'YER', 'amount' => '1000', 'starts_at' => now()->subDay()]);
        if ($units > 0) {
            app(StockService::class)->receive($p, $warehouse ?? $this->warehouse, $units);
        }

        return $p;
    }

    public function test_status_follows_available_units_and_threshold(): void
    {
        $many = $this->product(20);
        $limited = $this->product(5);
        $none = $this->product(0);

        $this->getJson("/api/v1/products/{$many->slug}")->assertJsonPath('data.availability', 'in_stock')->assertJsonPath('data.in_stock', true);
        $this->getJson("/api/v1/products/{$limited->slug}")->assertJsonPath('data.availability', 'limited');
        // D-164: a product with nothing available is hidden, not shown as out of stock.
        $this->getJson("/api/v1/products/{$none->slug}")->assertNotFound();

        config(['souqna.inventory.limited_threshold' => 2]);
        $this->getJson("/api/v1/products/{$limited->slug}")->assertJsonPath('data.availability', 'in_stock');
    }

    public function test_reservations_reduce_availability_and_inactive_warehouses_do_not_count(): void
    {
        $p = $this->product(6);
        $this->getJson("/api/v1/products/{$p->slug}")->assertJsonPath('data.availability', 'in_stock');

        $item = OrderItem::factory()->create(['product_id' => $p->id, 'quantity' => 6, 'unit_price' => '100.00', 'line_total' => '600.00']);
        app(StockService::class)->reserve($item);
        $this->getJson("/api/v1/products/{$p->slug}")->assertNotFound(); // D-164: hidden while nothing is available

        $closed = Warehouse::factory()->create(['is_active' => false]);
        $q = $this->product(50, $closed);
        $this->getJson("/api/v1/products/{$q->slug}")->assertNotFound();
    }

    public function test_public_responses_never_contain_quantities(): void
    {
        $p = $this->product(1234);

        $list = $this->getJson('/api/v1/products')->assertOk()->getContent();
        $detail = $this->getJson("/api/v1/products/{$p->slug}")->assertOk()->getContent();

        foreach ([$list, $detail] as $json) {
            $this->assertStringNotContainsString('1234', (string) $json);
            foreach (['available_units', 'quantity_on_hand', 'quantity_reserved', 'on_hand', 'reserved'] as $field) {
                $this->assertStringNotContainsString('"'.$field.'"', (string) $json);
            }
        }
    }

    public function test_list_availability_adds_no_query_per_product(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/v1/products?per_page=50')->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $this->product(3);
        $this->product(0);
        $few = $count();

        foreach (range(1, 8) as $i) {
            $this->product($i);
        }

        $this->assertSame($few, $count());
    }
}
