<?php

/*
| Child process for the P10 concurrency test (tests/Feature/Inventory/StockConcurrencyTest.php).
|
| Usage: php tests/Support/reserve-worker.php <orderItemId> <startAtMicrotime>
|
| Boots the application in its own PHP process (its own MySQL connection), waits until the shared
| start moment so both workers hit the database together, calls StockService::reserve(), and prints
| one JSON line: {"ok":true,"reservation_id":…} or {"ok":false,"code":"INSUFFICIENT_STOCK"}.
| The parent passes APP_ENV=testing and DB_DATABASE (the test database) in the environment.
*/

use App\Support\Api\ApiException;
use Illuminate\Contracts\Console\Kernel;
use Modules\Inventory\Services\StockService;
use Modules\Orders\Models\OrderItem;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $orderItemId, $startAt] = $argv + [null, null, null];

$item = OrderItem::query()->findOrFail((int) $orderItemId);
$service = $app->make(StockService::class);

// Open the connection before the barrier so connecting does not decide who wins.
$app['db']->connection()->getPdo();

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

try {
    $reservation = $service->reserve($item);
    echo json_encode(['ok' => true, 'reservation_id' => $reservation->id]), PHP_EOL;
} catch (ApiException $e) {
    echo json_encode(['ok' => false, 'code' => $e->errorCode]), PHP_EOL;
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => 'EXCEPTION', 'message' => $e->getMessage()]), PHP_EOL;
}
