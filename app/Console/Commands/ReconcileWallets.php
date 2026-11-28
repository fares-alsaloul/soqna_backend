<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Commissions\Enums\CommissionStatus;
use Modules\Commissions\Services\CommissionStateMachine;
use Modules\Wallet\Models\ResellerWallet;
use Modules\Wallet\Services\LedgerService;

/**
 * P16: checks that the ledger is the single source of truth (DD-07). Changes nothing.
 *
 * 1. Each wallet's cached balances equal the balances recomputed from its entries.
 * 2. Each commission's entries leave exactly its net amount in the bucket of its status (pending, approved,
 *    available) and nothing elsewhere; a cancelled or reversed commission leaves nothing.
 *    Paid commissions are checked with payouts (P17).
 *
 * Exit code 1 when anything differs, so it can run in CI or a scheduled health check.
 */
class ReconcileWallets extends Command
{
    protected $signature = 'wallets:reconcile';

    protected $description = 'Recompute commission wallet balances from the ledger and compare them with the cache and the commissions';

    public function handle(LedgerService $ledger): int
    {
        $problems = [];

        ResellerWallet::query()->orderBy('id')->chunk(500, function ($wallets) use ($ledger, &$problems): void {
            foreach ($wallets as $wallet) {
                foreach ($ledger->recompute($wallet) as $bucket => $expected) {
                    $cached = (string) $wallet->{$bucket.'_balance'};
                    if (bccomp($cached, $expected, 2) !== 0) {
                        $problems[] = "wallet {$wallet->id} ({$wallet->currency}) {$bucket}: cache {$cached}, ledger {$expected}";
                    }
                }
            }
        });

        $flows = DB::table('reseller_wallet_transactions')->whereNotNull('commission_id')
            ->selectRaw('commission_id, to_bucket, from_bucket, SUM(amount) as total')
            ->groupBy('commission_id', 'to_bucket', 'from_bucket')->get()->groupBy('commission_id');

        DB::table('commissions')->where('status', '!=', CommissionStatus::Paid->value)->orderBy('id')
            ->chunk(1000, function ($commissions) use ($flows, &$problems): void {
                foreach ($commissions as $c) {
                    $held = array_fill_keys(LedgerService::BUCKETS, '0');
                    foreach ($flows->get($c->id, collect()) as $flow) {
                        if ($flow->to_bucket !== null) {
                            $held[$flow->to_bucket] = bcadd($held[$flow->to_bucket], (string) $flow->total, 2);
                        }
                        if ($flow->from_bucket !== null) {
                            $held[$flow->from_bucket] = bcsub($held[$flow->from_bucket], (string) $flow->total, 2);
                        }
                    }
                    $bucket = CommissionStateMachine::BUCKET[$c->status] ?? null;
                    foreach ($held as $name => $amount) {
                        $expected = $name === $bucket ? (string) $c->net_amount : '0';
                        if (bccomp($amount, $expected, 2) !== 0) {
                            $problems[] = "commission {$c->public_id} ({$c->status}) {$name}: ledger {$amount}, expected {$expected}";
                        }
                    }
                }
            });

        if ($problems === []) {
            $this->info('Wallets reconciled: no differences.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }
        $this->error(count($problems).' difference(s).');

        return self::FAILURE;
    }
}
