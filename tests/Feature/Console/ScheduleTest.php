<?php

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/** P27 task 3: every timed job the launch relies on is in the scheduler, once, at the documented time. */
class ScheduleTest extends TestCase
{
    public function test_launch_jobs_are_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->mapWithKeys(fn ($e) => [trim(preg_replace('/^.*artisan["\']?\s+/', '', $e->command)) => $e->expression]);

        $expected = [
            'payments:expire-transfers' => '*/5 * * * *',
            'returns:close-windows' => '0 * * * *',
            'commissions:repair-missing' => '0 * * * *',
            'commissions:make-available' => '0 * * * *',
            'special-requests:expire-offers' => '0 * * * *',
            'wallets:reconcile' => '0 3 * * *',
            'inventory:reconcile' => '15 3 * * *',
        ];

        foreach ($expected as $command => $cron) {
            $this->assertSame($cron, $events[$command] ?? null, $command.' is not scheduled as documented');
        }
    }
}
