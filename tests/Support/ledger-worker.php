<?php

/*
| Child process for the P16 ledger concurrency test (tests/Feature/Wallet/LedgerConcurrencyTest.php).
|
| Usage: php tests/Support/ledger-worker.php <resellerProfileId> <count> <prefix> <startAtMicrotime>
|
| Boots the application with its own MySQL connection, waits for the shared start moment, then posts <count>
| commission_created entries of 100 YER to the same wallet and prints one JSON line {"ok":true,"posted":n}.
*/

use Illuminate\Contracts\Console\Kernel;
use Modules\Wallet\Enums\ResellerWalletTransactionEntryType as Entry;
use Modules\Wallet\Services\LedgerService;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $profileId, $count, $prefix, $startAt] = $argv + [null, null, null, null, null];

$ledger = $app->make(LedgerService::class);
$app['db']->connection()->getPdo();

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

$posted = 0;
try {
    for ($i = 0; $i < (int) $count; $i++) {
        $ledger->post((int) $profileId, 'YER', Entry::CommissionCreated, null, 'pending', '100', "{$prefix}-{$i}");
        $posted++;
    }
    echo json_encode(['ok' => true, 'posted' => $posted]), PHP_EOL;
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'posted' => $posted, 'error' => get_class($e).': '.$e->getMessage()]), PHP_EOL;
}
