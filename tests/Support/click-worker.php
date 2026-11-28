<?php

/*
| Child process for the P26 click concurrency test (tests/Feature/Referrals/ClickConcurrencyTest.php).
|
| Usage: php tests/Support/click-worker.php <linkId> <startAtMicrotime>
|
| Boots the application with its own MySQL connection, creates a new visitor, waits for the shared start moment,
| records a qualifying visit through AttributionService and prints one JSON line: {"ok":true} or {"ok":false,…}.
*/

use Illuminate\Contracts\Console\Kernel;
use Modules\Catalog\Models\Product;
use Modules\Referrals\Enums\ReferralClickLandingType;
use Modules\Referrals\Models\ReferralLink;
use Modules\Referrals\Services\AttributionService;
use Modules\Referrals\Services\VisitorService;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $linkId, $startAt] = $argv + [null, null, null];

$link = ReferralLink::query()->findOrFail((int) $linkId);
$product = Product::query()->findOrFail($link->product_id);
['visitor' => $visitor] = $app->make(VisitorService::class)->create();
$service = $app->make(AttributionService::class);
$app['db']->connection()->getPdo();

while (microtime(true) < (float) $startAt) {
    usleep(200);
}

try {
    $click = $service->recordVisit($link, $product, $visitor, null, ReferralClickLandingType::Product, null, [
        'ip' => '10.0.0.'.random_int(1, 250), 'user_agent' => 'Mozilla/5.0 (Linux; Android 14) Chrome/130',
    ]);
    echo json_encode(['ok' => true, 'qualified' => (bool) $click->is_qualified]), PHP_EOL;
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]), PHP_EOL;
}
