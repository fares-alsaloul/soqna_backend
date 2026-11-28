<?php

namespace Tests\Feature\Commissions;

use Illuminate\Support\Facades\DB;

/** P16 batch 5: wallets:reconcile finds tampering with the cache or with a commission (DD-07). */
class ReconcileWalletsTest extends CommissionTestCase
{
    public function test_a_clean_ledger_reconciles(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 2, $this->pan->id => 1]));
        $this->travel(8)->days();
        $this->artisan('returns:close-windows');

        $this->artisan('wallets:reconcile')->expectsOutput('Wallets reconciled: no differences.')->assertSuccessful();
        $this->assertNotNull($order);
    }

    public function test_a_tampered_cache_or_commission_is_reported(): void
    {
        $this->collect($this->order([$this->pot->id => 2]));

        DB::table('reseller_wallets')->update(['approved_balance' => '999']);
        $this->artisan('wallets:reconcile')
            ->expectsOutputToContain('approved: cache 999.00, ledger 600.00')
            ->assertFailed();

        DB::table('reseller_wallets')->update(['approved_balance' => '600']);
        DB::table('commissions')->update(['net_amount' => '500', 'reversed_amount' => '100']);
        $this->artisan('wallets:reconcile')->expectsOutputToContain('approved: ledger 600.00, expected 500.00')->assertFailed();

        DB::table('commissions')->update(['net_amount' => '600', 'reversed_amount' => '0']); // restored for tearDown
    }
}
