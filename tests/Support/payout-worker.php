<?php

/*
| Child process for the P17 payout concurrency test (tests/Feature/Payouts/PayoutConcurrencyTest.php).
|
| Usage: php tests/Support/payout-worker.php <userId> <accountId> <amount> <idempotencyKey> <startAtMicrotime>
|
| Boots the application with its own MySQL connection, waits for the shared start moment, requests a partial YER
| payout through PayoutService and prints one JSON line: {"ok":true,"id":…} or {"ok":false,"code":"…"}.
*/

use App\Models\User;
use App\Support\Api\ApiException;
use Illuminate\Contracts\Console\Kernel;
use Modules\Payouts\Enums\PayoutRequestRequestType;
use Modules\Payouts\Services\PayoutService;
use Modules\Resellers\Models\ResellerProfile;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $userId, $accountId, $amount, $key, $startAt] = $argv + [null, null, null, null, null, null];

$user = User::query()->findOrFail((int) $userId);
$profile = ResellerProfile::query()->where('user_id', $user->id)->firstOrFail();
$service = $app->make(PayoutService::class);
$app['db']->connection()->getPdo();

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

try {
    $payout = $service->request($profile, $user, 'YER', PayoutRequestRequestType::Partial, (string) $amount, (int) $accountId, 'YER', (string) $key);
    echo json_encode(['ok' => true, 'id' => $payout->id]), PHP_EOL;
} catch (ApiException $e) {
    echo json_encode(['ok' => false, 'code' => $e->errorCode]), PHP_EOL;
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'code' => get_class($e).': '.$e->getMessage()]), PHP_EOL;
}
