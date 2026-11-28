<?php

namespace Tests\Feature\Wallet;

use App\Support\Api\ApiException;
use Illuminate\Support\Facades\DB;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Wallet\Enums\ResellerWalletTransactionEntryType as Entry;
use Modules\Wallet\Services\LedgerService;
use Tests\Feature\Auth\AuthTestCase;

/** P16 batch 1: the ledger is the only way a commission wallet changes (DD-07, D-16, D-56, D-114). */
class LedgerServiceTest extends AuthTestCase
{
    private LedgerService $ledger;

    private int $profile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ledger = app(LedgerService::class);
        $this->profile = ResellerProfile::factory()->create()->id;
    }

    /** @return array<string, string> */
    private function balances(string $currency = 'YER'): array
    {
        $wallet = $this->ledger->walletOf($this->profile, $currency);
        $this->assertNotNull($wallet);

        return [
            'pending' => (string) $wallet->pending_balance, 'approved' => (string) $wallet->approved_balance,
            'available' => (string) $wallet->available_balance, 'reserved' => (string) $wallet->reserved_balance,
        ];
    }

    public function test_commission_moves_through_the_buckets_and_the_cache_matches_the_ledger(): void
    {
        $this->assertNull($this->ledger->walletOf($this->profile, 'YER'));

        $this->ledger->post($this->profile, 'YER', Entry::CommissionCreated, null, 'pending', '1300', 'c-1');
        $this->assertSame(['pending' => '1300.00', 'approved' => '0.00', 'available' => '0.00', 'reserved' => '0.00'], $this->balances());

        $this->ledger->post($this->profile, 'YER', Entry::CommissionApproved, 'pending', 'approved', '1300', 'c-2');
        $this->ledger->post($this->profile, 'YER', Entry::CommissionMadeAvailable, 'approved', 'available', '1000', 'c-3');
        $this->assertSame(['pending' => '0.00', 'approved' => '300.00', 'available' => '1000.00', 'reserved' => '0.00'], $this->balances());

        $wallet = $this->ledger->walletOf($this->profile, 'YER');
        $this->assertNotNull($wallet);
        $this->assertSame($this->balances(), $this->ledger->recompute($wallet));
        $this->assertSame(3, DB::table('reseller_wallet_transactions')->count());
    }

    public function test_same_key_returns_the_first_entry_and_another_movement_is_refused(): void
    {
        $first = $this->ledger->post($this->profile, 'YER', Entry::CommissionCreated, null, 'pending', '300', 'item-7');
        $again = $this->ledger->post($this->profile, 'YER', Entry::CommissionCreated, null, 'pending', '300', 'item-7');

        $this->assertSame($first->id, $again->id);
        $this->assertSame('300.00', $this->balances()['pending']);

        $this->expectException(ApiException::class);
        $this->ledger->post($this->profile, 'YER', Entry::CommissionCreated, null, 'pending', '400', 'item-7');
    }

    public function test_prompt_18_each_currency_has_its_own_wallet(): void
    {
        $this->ledger->post($this->profile, 'YER', Entry::CommissionCreated, null, 'pending', '1300', 'y-1');
        $this->ledger->post($this->profile, 'SAR', Entry::CommissionCreated, null, 'pending', '15.50', 's-1');

        $this->assertSame('1300.00', $this->balances('YER')['pending']);
        $this->assertSame('15.50', $this->balances('SAR')['pending']);
        $this->assertSame(2, DB::table('reseller_wallets')->where('reseller_profile_id', $this->profile)->count());
    }

    public function test_only_allowed_moves_and_amounts(): void
    {
        foreach ([
            fn () => $this->ledger->post($this->profile, 'YER', Entry::CommissionCreated, null, 'available', '10', 'x-1'), // created goes to pending only
            fn () => $this->ledger->post($this->profile, 'YER', Entry::CommissionMadeAvailable, 'pending', 'available', '10', 'x-2'),
            fn () => $this->ledger->post($this->profile, 'YER', Entry::PayoutPaid, 'available', null, '10', 'x-3'),
        ] as $call) {
            try {
                $call();
                $this->fail('Move accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['0', '-5', '10.5'] as $bad) { // YER has no decimals
            try {
                $this->ledger->post($this->profile, 'YER', Entry::CommissionCreated, null, 'pending', $bad, "bad-{$bad}");
                $this->fail("Amount {$bad} accepted");
            } catch (ApiException $e) {
                $this->assertSame('VALIDATION_FAILED', $e->errorCode);
            }
        }
        $this->assertSame(0, DB::table('reseller_wallet_transactions')->count());
    }

    public function test_balances_never_go_below_zero_except_available_by_clawback_or_reversal(): void
    {
        $this->ledger->post($this->profile, 'YER', Entry::CommissionCreated, null, 'pending', '300', 'p-1');

        try {
            $this->ledger->post($this->profile, 'YER', Entry::CommissionApproved, 'pending', 'approved', '500', 'p-2');
            $this->fail('pending went negative');
        } catch (ApiException $e) {
            $this->assertSame('CONFLICT_STATE', $e->errorCode);
        }
        try {
            $this->ledger->post($this->profile, 'YER', Entry::Adjustment, 'available', null, '50', 'p-3');
            $this->fail('adjustment took available below zero');
        } catch (ApiException $e) {
            $this->assertSame('INSUFFICIENT_AVAILABLE_BALANCE', $e->errorCode);
        }

        // D-56: a late refund may take the available balance below zero.
        $this->ledger->post($this->profile, 'YER', Entry::Clawback, 'available', null, '200', 'p-4');
        $this->assertSame('-200.00', $this->balances()['available']);
        $this->assertSame('300.00', $this->balances()['pending']);
    }

    public function test_entries_are_immutable(): void
    {
        $entry = $this->ledger->post($this->profile, 'YER', Entry::CommissionCreated, null, 'pending', '300', 'imm-1');

        $this->assertSame([], array_diff(['wallet_id', 'entry_type', 'amount', 'idempotency_key'], array_keys($entry->getAttributes())));
        $this->assertNull($entry::UPDATED_AT); // no update timestamp: corrections are new entries
    }
}
