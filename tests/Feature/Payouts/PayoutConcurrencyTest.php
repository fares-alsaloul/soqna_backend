<?php

namespace Tests\Feature\Payouts;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Modules\Payouts\Enums\PayoutFeeRuleFeeType;
use Modules\Payouts\Enums\PayoutFeeRuleMethodType;
use Modules\Payouts\Enums\ResellerPayoutAccountMethodType;
use Modules\Payouts\Models\ResellerPayoutAccount;
use Modules\Payouts\Services\PayoutFeeService;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Wallet\Enums\ResellerWalletTransactionEntryType as Entry;
use Modules\Wallet\Services\LedgerService;
use Tests\TestCase;

/**
 * P17 acceptance (prompt 16): two payout requests at the same moment, in separate processes, whose total exceeds the
 * available balance: exactly one is held. And the same Idempotency-Key twice at once creates one request.
 */
class PayoutConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    private User $user;

    private ResellerPayoutAccount $account;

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

        $profile = ResellerProfile::factory()->create();
        $this->user = User::query()->findOrFail($profile->user_id);
        $this->account = new ResellerPayoutAccount;
        $this->account->forceFill([
            'reseller_profile_id' => $profile->id, 'method_type' => ResellerPayoutAccountMethodType::Bank, 'method_name' => 'b',
            'account_details_encrypted' => ['account_name' => 'a', 'account_number' => '1'], 'is_default' => true, 'is_active' => true, 'otp_verified_at' => now(),
        ])->save();
        app(PayoutFeeService::class)->addPayoutRule(PayoutFeeRuleMethodType::Bank, 'YER', PayoutFeeRuleFeeType::Fixed, '0', null, null, User::factory()->create());
        app(LedgerService::class)->post($profile->id, 'YER', Entry::Adjustment, null, 'available', '1300', 'seed-available', ['note' => 'test balance']);
    }

    /**
     * @param  list<array{0: string, 1: string}>  $runs  [amount, key]
     * @return list<array<string, mixed>>
     */
    private function race(array $runs): array
    {
        $startAt = sprintf('%.6F', microtime(true) + 3.0);
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => (string) config('database.connections.mysql.database'), 'CACHE_STORE' => 'array'];
        $processes = array_map(fn (array $r) => Process::path(base_path())->env($env)->timeout(90)
            ->start([PHP_BINARY, 'tests/Support/payout-worker.php', (string) $this->user->id, (string) $this->account->id, $r[0], $r[1], $startAt]), $runs);

        return array_map(function ($process) {
            $result = $process->wait();
            $lines = array_values(array_filter(explode("\n", trim($result->output())), fn ($l) => str_starts_with($l, '{')));
            $this->assertNotEmpty($lines, 'Worker printed no result: '.$result->errorOutput());

            return json_decode((string) end($lines), true);
        }, $processes);
    }

    public function test_two_payouts_over_the_balance_at_once_only_one_is_held(): void
    {
        $results = $this->race([['1000', 'race-payout-key-aaa'], ['1000', 'race-payout-key-bbb']]);

        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['ok'])), json_encode($results));
        $this->assertContains('INSUFFICIENT_AVAILABLE_BALANCE', array_column($results, 'code'));
        $this->assertSame(1, DB::table('payout_requests')->count());
        $wallet = DB::table('reseller_wallets')->first();
        $this->assertSame(['300.00', '1000.00'], [(string) $wallet?->available_balance, (string) $wallet?->reserved_balance]);
    }

    public function test_the_same_key_twice_at_once_creates_one_payout(): void
    {
        $results = $this->race([['500', 'same-payout-key-xyz'], ['500', 'same-payout-key-xyz']]);

        $this->assertSame([true, true], array_column($results, 'ok'), json_encode($results));
        $this->assertSame($results[0]['id'], $results[1]['id']);
        $this->assertSame(1, DB::table('payout_requests')->count());
        $this->assertSame('800.00', (string) DB::table('reseller_wallets')->value('available_balance'));
    }
}
