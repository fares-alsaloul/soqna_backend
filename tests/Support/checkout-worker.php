<?php

/*
| Child process for the P13 concurrency test (tests/Feature/Checkout/CheckoutConcurrencyTest.php).
|
| Usage: php tests/Support/checkout-worker.php <userId> <addressId> <idempotencyKey> <startAtMicrotime>
|
| Boots the application with its own MySQL connection, waits for the shared start moment, places a COD order through
| CheckoutService and prints one JSON line: {"ok":true,"order_id":…} or {"ok":false,"code":"INSUFFICIENT_STOCK"}.
*/

use App\Models\User;
use App\Support\Api\ApiException;
use Illuminate\Contracts\Console\Kernel;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Services\CheckoutService;
use Modules\Users\Models\Address;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $userId, $addressId, $key, $startAt] = $argv + [null, null, null, null, null];

$user = User::query()->findOrFail((int) $userId);
$address = Address::query()->with('deliveryZone')->findOrFail((int) $addressId);
$service = $app->make(CheckoutService::class);
$app['db']->connection()->getPdo();

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

try {
    $result = $service->place($user, $address, OrderPaymentMethod::Cod, 'YER', (string) $key, null, null);
    echo json_encode(['ok' => true, 'order_id' => $result['order']->id, 'created' => $result['created']]), PHP_EOL;
} catch (ApiException $e) {
    echo json_encode(['ok' => false, 'code' => $e->errorCode]), PHP_EOL;
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => 'EXCEPTION', 'message' => $e->getMessage()]), PHP_EOL;
}
