<?php

namespace Modules\Wallet\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Currency\Models\Currency;
use Modules\Wallet\Enums\ResellerWalletTransactionEntryType as Entry;
use Modules\Wallet\Models\ResellerWallet;
use Modules\Wallet\Models\ResellerWalletTransaction;

/**
 * The only way a marketer's commission wallet changes (P16, DD-07, D-52, D-114).
 *
 * - One wallet per marketer and currency, created on its first entry; currencies are never mixed (D-16, D-28).
 * - Entries are immutable: a correction is a new entry. Each has a unique idempotency key: the same key with the
 *   same movement returns the first entry, with another movement it is DUPLICATE_REQUEST.
 * - Only commission and payout movements exist (K-08), each with its allowed buckets.
 * - The four balances on the wallet are a cache of the ledger, updated in the same transaction under a row lock.
 *   Only the available balance may go negative, and only through a clawback or a reversal (D-56).
 */
class LedgerService
{
    /** Entry type => allowed [from, to] bucket pairs. null = outside the wallet. */
    private const MOVES = [
        'commission_created' => [[null, 'pending']],
        'commission_approved' => [['pending', 'approved']],
        'commission_made_available' => [['approved', 'available']],
        'commission_cancelled' => [['pending', null], ['approved', null]],
        'commission_reversed' => [['pending', null], ['approved', null], ['available', null]],
        'clawback' => [['available', null]],
        'payout_reserved' => [['available', 'reserved']],
        'payout_released' => [['reserved', 'available']],
        'payout_paid' => [['reserved', null]],
        'adjustment' => [[null, 'available'], ['available', null]],
    ];

    /** May take the available balance below zero (D-56). */
    private const MAY_GO_NEGATIVE = ['clawback', 'commission_reversed'];

    public const BUCKETS = ['pending', 'approved', 'available', 'reserved'];

    /**
     * @param  array{commission_id?: int, payout_request_id?: int, reversal_of_id?: int, note?: string|null, actor?: User|null}  $refs
     */
    public function post(int $resellerProfileId, string $currency, Entry $type, ?string $from, ?string $to, string $amount, string $idempotencyKey, array $refs = []): ResellerWalletTransaction
    {
        if (! in_array([$from, $to], self::MOVES[$type->value], true)) {
            throw new \InvalidArgumentException("{$type->value} cannot move from ".($from ?? 'outside').' to '.($to ?? 'outside').'.');
        }
        $decimals = (int) (Currency::query()->whereKey($currency)->value('decimal_places') ?? throw new \InvalidArgumentException("Unknown currency {$currency}."));
        if (bccomp($amount, '0', 2) <= 0 || bccomp(bcadd($amount, '0', $decimals), $amount, 2) !== 0) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['amount' => [__('wallet.amount_invalid', ['decimals' => $decimals])]]);
        }

        if (($existing = $this->existing($idempotencyKey, $resellerProfileId, $currency, $type, $from, $to, $amount)) !== null) {
            return $existing;
        }

        // The wallet row exists before the locking transaction: locking a missing row takes gap locks, and two first
        // entries for the same wallet would then deadlock. The unique (reseller, currency) index keeps it single.
        if ($this->walletOf($resellerProfileId, $currency) === null) {
            DB::table('reseller_wallets')->insertOrIgnore(['reseller_profile_id' => $resellerProfileId, 'currency' => $currency, 'created_at' => now()]);
        }

        try {
            return DB::transaction(function () use ($resellerProfileId, $currency, $type, $from, $to, $amount, $idempotencyKey, $refs): ResellerWalletTransaction {
                $wallet = $this->lockWallet($resellerProfileId, $currency);
                if ($wallet->currency !== $currency) {
                    throw new \LogicException('Wallet currency mismatch.'); // defensive: wallets are looked up per currency
                }

                $balances = [];
                foreach (self::BUCKETS as $bucket) {
                    $balances[$bucket] = (string) $wallet->{$bucket.'_balance'};
                }
                if ($from !== null) {
                    $balances[$from] = bcsub($balances[$from], $amount, 2);
                    $negativeAllowed = $from === 'available' && in_array($type->value, self::MAY_GO_NEGATIVE, true);
                    if (bccomp($balances[$from], '0', 2) < 0 && ! $negativeAllowed) {
                        throw $from === 'available'
                            ? new ApiException('INSUFFICIENT_AVAILABLE_BALANCE', 422, 'wallet.insufficient_available_balance')
                            : new ApiException(ErrorCode::ConflictState->value, 409, 'wallet.insufficient_balance', ['bucket' => $from]);
                    }
                }
                if ($to !== null) {
                    $balances[$to] = bcadd($balances[$to], $amount, 2);
                }

                $entry = new ResellerWalletTransaction;
                $entry->forceFill([
                    'wallet_id' => $wallet->id,
                    'entry_type' => $type,
                    'from_bucket' => $from,
                    'to_bucket' => $to,
                    'amount' => $amount,
                    'currency' => $currency,
                    'commission_id' => $refs['commission_id'] ?? null,
                    'payout_request_id' => $refs['payout_request_id'] ?? null,
                    'reversal_of_id' => $refs['reversal_of_id'] ?? null,
                    'idempotency_key' => $idempotencyKey,
                    'note' => isset($refs['note']) ? mb_substr((string) $refs['note'], 0, 500) : null,
                    'created_by' => ($refs['actor'] ?? null)?->id,
                ])->save();

                $wallet->forceFill([
                    'pending_balance' => $balances['pending'],
                    'approved_balance' => $balances['approved'],
                    'available_balance' => $balances['available'],
                    'reserved_balance' => $balances['reserved'],
                ])->save();

                return $entry;
            });
        } catch (QueryException $e) {
            // A parallel request with the same key won the unique index: return its entry if it is the same movement.
            return $this->existing($idempotencyKey, $resellerProfileId, $currency, $type, $from, $to, $amount) ?? throw $e;
        }
    }

    public function walletOf(int $resellerProfileId, string $currency): ?ResellerWallet
    {
        return ResellerWallet::query()->where('reseller_profile_id', $resellerProfileId)->where('currency', $currency)->first();
    }

    /**
     * Balances recomputed from the ledger alone: per bucket, sum(to) − sum(from).
     *
     * @return array<string, string>
     */
    public function recompute(ResellerWallet $wallet): array
    {
        $result = [];
        foreach (self::BUCKETS as $bucket) {
            $in = (string) DB::table('reseller_wallet_transactions')->where('wallet_id', $wallet->id)->where('to_bucket', $bucket)->sum('amount');
            $out = (string) DB::table('reseller_wallet_transactions')->where('wallet_id', $wallet->id)->where('from_bucket', $bucket)->sum('amount');
            $result[$bucket] = bcsub($in, $out, 2);
        }

        return $result;
    }

    private function lockWallet(int $resellerProfileId, string $currency): ResellerWallet
    {
        // Created by post() before the transaction, so this locks an existing row.
        return ResellerWallet::query()->where('reseller_profile_id', $resellerProfileId)->where('currency', $currency)->lockForUpdate()->firstOrFail();
    }

    /**
     * The entry already stored under this key, if any. Reads the database, so a second call may differ.
     *
     * @phpstan-impure
     */
    private function existing(string $key, int $resellerProfileId, string $currency, Entry $type, ?string $from, ?string $to, string $amount): ?ResellerWalletTransaction
    {
        $entry = ResellerWalletTransaction::query()->where('idempotency_key', $key)->first();
        if ($entry === null) {
            return null;
        }
        $wallet = ResellerWallet::query()->find($entry->wallet_id);
        $same = $wallet?->reseller_profile_id === $resellerProfileId && $entry->currency === $currency && $entry->entry_type === $type
            && $entry->from_bucket === $from && $entry->to_bucket === $to && bccomp((string) $entry->amount, $amount, 2) === 0;

        return $same ? $entry : throw ApiException::fromCode(ErrorCode::DuplicateRequest);
    }
}
