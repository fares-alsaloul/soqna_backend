<?php

namespace Tests\Feature\Wallet;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Wallet\Services\LedgerService;
use Tests\TestCase;

/**
 * P16 acceptance: two processes post to the same wallet at the same moment (separate MySQL connections). The row
 * lock serialises them: every entry is kept and the balance equals the ledger. Same method as the P10/P13 tests.
 */
class LedgerConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        $this->truncateTablesForAllConnections(); // committed data: clean after the test too

        parent::tearDown();
    }

    public function test_parallel_entries_on_one_wallet_keep_a_correct_balance(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $profile = ResellerProfile::factory()->create()->id;

        $startAt = sprintf('%.6F', microtime(true) + 3.0);
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => (string) config('database.connections.mysql.database'), 'CACHE_STORE' => 'array'];
        $processes = array_map(fn (string $prefix) => Process::path(base_path())->env($env)->timeout(90)
            ->start([PHP_BINARY, 'tests/Support/ledger-worker.php', (string) $profile, '15', $prefix, $startAt]), ['a', 'b']);

        foreach ($processes as $process) {
            $result = $process->wait();
            $lines = array_values(array_filter(explode("\n", trim($result->output())), fn ($l) => str_starts_with($l, '{')));
            $this->assertNotEmpty($lines, 'Worker printed no result: '.$result->errorOutput());
            $this->assertSame(['ok' => true, 'posted' => 15], json_decode((string) end($lines), true));
        }

        $wallet = app(LedgerService::class)->walletOf($profile, 'YER');
        $this->assertNotNull($wallet);
        $this->assertSame(1, DB::table('reseller_wallets')->where('reseller_profile_id', $profile)->count(), 'one wallet despite the race to create it');
        $this->assertSame(30, DB::table('reseller_wallet_transactions')->count());
        $this->assertSame('3000.00', (string) $wallet->pending_balance);
        $this->assertSame('3000.00', app(LedgerService::class)->recompute($wallet)['pending']);
    }
}
