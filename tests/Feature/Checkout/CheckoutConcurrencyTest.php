<?php

namespace Tests\Feature\Checkout;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Modules\Auth\Models\Role;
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
use Modules\Users\Models\Address;
use Tests\TestCase;

/**
 * P13 acceptance (prompt 20, order part): two customers place an order for the last unit at the same moment, in two
 * separate PHP processes with their own MySQL connections. Exactly one order is created; the other gets
 * INSUFFICIENT_STOCK and leaves nothing behind. Also: the same Idempotency-Key sent twice at once creates one order.
 * Same method as tests/Feature/Inventory/StockConcurrencyTest.php.
 */
class CheckoutConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    private Product $product;

    private DeliveryZone $zone;

    protected function tearDown(): void
    {
        $this->truncateTablesForAllConnections(); // committed data: clean after the test too

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->assertSame('mysql', DB::connection()->getDriverName());

        $admin = User::factory()->create();
        $this->actingAs($admin);
        $this->zone = DeliveryZone::factory()->create(['is_active' => true]);
        app(DeliveryFeeService::class)->setFee($this->zone, 'YER', '1000', null, $admin);
        $this->product = Product::factory()->create(['status' => ProductStatus::Active, 'category_id' => Category::factory()->create()->id]);
        ProductTranslation::factory()->create(['product_id' => $this->product->id, 'locale' => 'ar', 'name' => 'قدر']);
        app(PricingService::class)->setPrice($this->product, 'YER', '15000');
        app(StockService::class)->receive($this->product, Warehouse::factory()->create(['priority' => 1, 'is_active' => true]), 1);
        $this->app['auth']->forgetGuards();
    }

    /** @return array{0: User, 1: Address} a customer with the product in the cart */
    private function buyer(): array
    {
        $user = User::factory()->create(['preferred_currency' => 'YER']);
        $user->roles()->attach(Role::query()->where('code', 'customer')->value('id'));
        $cart = DB::table('carts')->insertGetId(['user_id' => $user->id, 'currency' => 'YER', 'created_at' => now()]);
        DB::table('cart_items')->insert(['cart_id' => $cart, 'product_id' => $this->product->id, 'quantity' => 1, 'created_at' => now()]);

        return [$user, Address::factory()->create(['user_id' => $user->id, 'delivery_zone_id' => $this->zone->id, 'is_active' => true])];
    }

    /**
     * @param  list<array{0: int, 1: int, 2: string}>  $runs  [user id, address id, key]
     * @return list<array<string, mixed>>
     */
    private function race(array $runs): array
    {
        $startAt = sprintf('%.6F', microtime(true) + 3.0);
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => (string) config('database.connections.mysql.database'), 'CACHE_STORE' => 'array'];

        $processes = array_map(fn (array $r) => Process::path(base_path())->env($env)->timeout(60)
            ->start([PHP_BINARY, 'tests/Support/checkout-worker.php', (string) $r[0], (string) $r[1], $r[2], $startAt]), $runs);

        return array_map(function ($process) {
            $result = $process->wait();
            $lines = array_values(array_filter(explode("\n", trim($result->output())), fn ($l) => str_starts_with($l, '{')));
            $this->assertNotEmpty($lines, 'Worker printed no result: '.$result->errorOutput());

            return json_decode((string) end($lines), true);
        }, $processes);
    }

    public function test_two_customers_racing_for_the_last_unit_only_one_order(): void
    {
        [$a, $addressA] = $this->buyer();
        [$b, $addressB] = $this->buyer();

        $results = $this->race([[$a->id, $addressA->id, 'race-key-a-0000001'], [$b->id, $addressB->id, 'race-key-b-0000001']]);

        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['ok'])), json_encode($results));
        $loser = array_values(array_filter($results, fn ($r) => ! $r['ok']))[0] ?? [];
        $this->assertSame('INSUFFICIENT_STOCK', $loser['code'] ?? null, json_encode($results));

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, DB::table('order_items')->count(), 'the losing order left nothing behind');
        $this->assertSame(1, DB::table('stock_reservations')->count());
        $row = DB::table('product_stock')->where('product_id', $this->product->id)->first();
        $this->assertSame([1, 1], [(int) $row->quantity_on_hand, (int) $row->quantity_reserved]);
    }

    public function test_same_idempotency_key_at_once_creates_one_order(): void
    {
        DB::table('product_stock')->update(['quantity_on_hand' => 5]);
        [$user, $address] = $this->buyer();

        $results = $this->race([[$user->id, $address->id, 'same-key-race-00001'], [$user->id, $address->id, 'same-key-race-00001']]);

        $ok = array_values(array_filter($results, fn ($r) => $r['ok']));
        $this->assertCount(2, $ok, 'both requests get the same order: '.json_encode($results));
        $this->assertSame(1, Order::query()->count(), json_encode($results));
        $this->assertSame(1, DB::table('stock_reservations')->count());
        foreach ($ok as $r) {
            $this->assertSame(Order::query()->value('id'), $r['order_id']);
        }
    }
}
