<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| P27 task 3: daily reconciliation of the money ledger and the stock ledger. Both commands change nothing and
| exit 1 on any difference; a failure is logged as critical so the error tracker and log alerts pick it up
| (docs/launch/monitoring.md). They run after the nightly backup (02:00, deploy/backup/backup.sh).
*/
Schedule::command('wallets:reconcile')->dailyAt('03:00')->withoutOverlapping()->onOneServer()
    ->onFailure(fn () => Log::critical('reconciliation.failed', ['check' => 'wallets:reconcile']));

Schedule::command('inventory:reconcile')->dailyAt('03:15')->withoutOverlapping()->onOneServer()
    ->onFailure(fn () => Log::critical('reconciliation.failed', ['check' => 'inventory:reconcile']));
