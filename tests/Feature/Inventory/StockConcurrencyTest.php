<?php

namespace Tests\Feature\Inventory;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Modules\Catalog\Models\Product;
use Modules\Inventory\Models\StockReservation;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Models\OrderItem;
use Tests\TestCase;

/**
 * P10 acceptance (prompt 20, inventory part): a real concurrency test on MySQL.
 *
 * Method: the data is committed (DatabaseTruncation, not a wrapping transaction, so other
 * connections can see it). Several separate PHP processes (tests/Support/reserve-worker.php), each
 * with its own MySQL connection, wait for the same start moment and call StockService::reserve()
 * together. SELECT … FOR UPDATE on product_stock makes them run one after the other: exactly one
 * wins the last unit, the others get INSUFFICIENT_STOCK, and the balance never goes wrong.
 * Each scenario repeats several rounds to give the race many chances to show.
 */
class StockConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    private const ROUNDS = 5;

    protected function tearDown(): void
    {
        // The data here is committed (not rolled back). DatabaseTruncation only cleans before a test, so clean
        // after it too: otherwise its rows (orders, delivery zones, …) leak into the tests that run next.
        $this->truncateTablesForAllConnections();

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->assertSame('mysql', DB::connection()->getDriverName(), 'The concurrency test needs MySQL, not SQLite.');
    }

    /** @param  list<int>  $orderItemIds  one worker per id
     * @return list<array{ok: bool, reservation_id?: int, code?: string, message?: string}>
     */
    private function raceReserve(array $orderItemIds): array
    {
        $startAt = microtime(true) + 3.0; // time for every process to boot and connect
        $env = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => (string) config('database.connections.mysql.database'),
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
        ];

        $processes = array_map(
            fn (int $id) => Process::path(base_path())->env($env)->timeout(60)
                ->start([PHP_BINARY, 'tests/Support/reserve-worker.php', (string) $id, sprintf('%.6F', $startAt)]),
            $orderItemIds,
        );

        return array_map(function ($process) {
            $result = $process->wait();
            $lines = array_values(array_filter(explode("\n", trim($result->output())), fn ($l) => str_starts_with($l, '{')));
            $this->assertNotEmpty($lines, 'Worker printed no result: '.$result->errorOutput());

            return json_decode((string) end($lines), true);
        }, $processes);
    }

    private function item(Product $product): OrderItem
    {
        return OrderItem::factory()->create(['product_id' => $product->id, 'quantity' => 1, 'unit_price' => '100.00', 'line_total' => '100.00']);
    }

    public function test_two_orders_racing_for_the_last_unit_only_one_wins(): void
    {
        $warehouse = Warehouse::factory()->create(['priority' => 1, 'is_active' => true]);

        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $product = Product::factory()->create();
            app(StockService::class)->receive($product, $warehouse, 1);

            $results = $this->raceReserve([$this->item($product)->id, $this->item($product)->id]);

            $this->assertSame(1, count(array_filter($results, fn ($r) => $r['ok'])), "round {$round}: ".json_encode($results));
            $losers = array_values(array_filter($results, fn ($r) => ! $r['ok']));
            $this->assertSame('INSUFFICIENT_STOCK', $losers[0]['code'] ?? null, "round {$round}: ".json_encode($results));

            $row = DB::table('product_stock')->where('product_id', $product->id)->first();
            $this->assertSame([1, 1], [(int) $row->quantity_on_hand, (int) $row->quantity_reserved], "round {$round}");
            $this->assertSame(1, StockReservation::query()->where('product_id', $product->id)->count());
        }
    }

    public function test_many_orders_never_oversell(): void
    {
        $warehouse = Warehouse::factory()->create(['priority' => 1, 'is_active' => true]);
        $product = Product::factory()->create();
        app(StockService::class)->receive($product, $warehouse, 3);

        $ids = array_map(fn () => $this->item($product)->id, range(1, 6));
        $results = $this->raceReserve($ids);

        $this->assertSame(3, count(array_filter($results, fn ($r) => $r['ok'])), json_encode($results));
        $row = DB::table('product_stock')->where('product_id', $product->id)->first();
        $this->assertSame([3, 3], [(int) $row->quantity_on_hand, (int) $row->quantity_reserved]);
    }

    public function test_the_same_order_item_twice_at_once_reserves_once(): void
    {
        $warehouse = Warehouse::factory()->create(['priority' => 1, 'is_active' => true]);
        $product = Product::factory()->create();
        app(StockService::class)->receive($product, $warehouse, 5);
        $item = $this->item($product);

        $results = $this->raceReserve([$item->id, $item->id]);

        $this->assertTrue($results[0]['ok'] && $results[1]['ok'], json_encode($results));
        $this->assertSame($results[0]['reservation_id'], $results[1]['reservation_id']);
        $row = DB::table('product_stock')->where('product_id', $product->id)->first();
        $this->assertSame(1, (int) $row->quantity_reserved);
        $this->assertSame(1, DB::table('stock_movements')->where('product_id', $product->id)->where('movement_type', 'reservation')->count());
    }
}
