<?php

namespace Modules\Payouts\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Commissions\Enums\CommissionStatus;
use Modules\Currency\Services\ExchangeRateService;
use Modules\Payouts\Enums\PayoutFeeRuleMethodType as Method;
use Modules\Payouts\Enums\PayoutRequestItemStatus as ItemStatus;
use Modules\Payouts\Enums\PayoutRequestRequestType as RequestType;
use Modules\Payouts\Enums\PayoutRequestStatus as Status;
use Modules\Payouts\Events\PayoutRequested;
use Modules\Payouts\Models\PayoutRequest;
use Modules\Payouts\Models\ResellerPayoutAccount;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Wallet\Enums\ResellerWalletTransactionEntryType as Entry;
use Modules\Wallet\Models\ResellerWallet;
use Modules\Wallet\Services\LedgerService;

/**
 * Manual payouts of commission balances (P17, D-09, D-15, D-16, D-25, D-26, D-56, D-66, D-96, D-120 to D-125).
 *
 * The amounts are always computed on the server, never taken from the app's preview:
 *   gross (wallet currency) → converted (payout currency, rate fixed now) → − conversion fee → − payout fee → net.
 * Submitting holds the gross amount (available → reserved) and allocates it to the oldest available commissions;
 * a commission may be split across payouts, but never beyond its net (D-15).
 */
class PayoutService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly PayoutFeeService $fees,
        private readonly ExchangeRateService $rates,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The figures for a payout, computed now. Throws when it cannot be paid.
     *
     * @return array{wallet: ResellerWallet, account: ResellerPayoutAccount, type: RequestType, gross: string, payout_currency: string,
     *               rate: ?string, rate_id: ?int, converted: string, conversion_fee: string, payout_fee: string, net: string, min_amount: ?string}
     */
    public function quote(ResellerProfile $profile, string $walletCurrency, RequestType $type, ?string $amount, int $accountId, string $payoutCurrency, ?ResellerWallet $locked = null): array
    {
        $wallet = $locked ?? $this->ledger->walletOf($profile->id, $walletCurrency) ?? $this->invalid('currency', __('payouts.no_wallet'));
        $available = (string) $wallet->available_balance;
        if (bccomp($available, '0', 2) < 0) {
            throw new ApiException('WALLET_BALANCE_NEGATIVE', 409, 'wallet.balance_negative'); // D-56
        }

        $account = ResellerPayoutAccount::query()->where('reseller_profile_id', $profile->id)->where('is_active', true)->find($accountId)
            ?? $this->invalid('payout_account_id', __('payouts.account_inactive'));

        $walletDecimals = $this->fees->decimals($walletCurrency);
        $gross = $type === RequestType::Full ? $available : (string) $amount;
        if ($type === RequestType::Partial && preg_match($walletDecimals > 0 ? '/^\d{1,16}(\.\d{1,'.$walletDecimals.'})?$/' : '/^\d{1,16}$/', $gross) !== 1) {
            $this->invalid('amount', __('payouts.amount_decimals', ['decimals' => $walletDecimals]));
        }
        if (bccomp($gross, '0', 2) <= 0 || bccomp($gross, $available, 2) > 0) {
            throw new ApiException('INSUFFICIENT_AVAILABLE_BALANCE', 422, 'wallet.insufficient_available_balance');
        }

        // D-120, D-121: the method supports the payout currency only while a fee rule is in force for it.
        $method = Method::from($account->method_type->value);
        $rule = $this->fees->payoutRule($method, $payoutCurrency) ?? $this->invalid('payout_currency', __('payouts.method_not_configured'));

        $payoutDecimals = $this->fees->decimals($payoutCurrency);
        $rate = null;
        $rateId = null;
        $conversionFee = bcadd('0', '0', $payoutDecimals);
        if ($payoutCurrency === $walletCurrency) {
            $converted = $gross;
        } else {
            $conversion = $this->rates->convert($gross, $walletCurrency, $payoutCurrency) // D-125: the direct rate in force
                ?? throw new ApiException('EXCHANGE_RATE_UNAVAILABLE', 422, 'currency.exchange_rate_unavailable');
            [$converted, $rate, $rateId] = [$conversion['amount'], $conversion['rate'], $conversion['rate_id']];
            $conversionRule = $this->fees->conversionRule($walletCurrency, $payoutCurrency) ?? $this->invalid('payout_currency', __('payouts.conversion_not_configured'));
            $conversionFee = $this->fees->fee($conversionRule->fee_type->value, (string) $conversionRule->fee_value, $converted, $payoutDecimals);
        }

        if ($rule->min_amount !== null && bccomp($converted, (string) $rule->min_amount, 2) < 0) {
            throw new ApiException('PAYOUT_BELOW_MINIMUM', 422, 'payouts.below_minimum', ['min' => $rule->min_amount.' '.$payoutCurrency]);
        }
        $afterConversion = bcsub($converted, $conversionFee, $payoutDecimals);
        $payoutFee = $this->fees->fee($rule->fee_type, (string) $rule->fee_value, $afterConversion, $payoutDecimals);
        $net = bcsub($afterConversion, $payoutFee, $payoutDecimals);
        if (bccomp($net, '0', 2) <= 0) {
            $this->invalid('amount', __('payouts.net_not_positive'));
        }

        return [
            'wallet' => $wallet, 'account' => $account, 'type' => $type, 'gross' => bcadd($gross, '0', $walletDecimals), 'payout_currency' => $payoutCurrency,
            'rate' => $rate, 'rate_id' => $rateId, 'converted' => $converted, 'conversion_fee' => $conversionFee, 'payout_fee' => $payoutFee,
            'net' => $net, 'min_amount' => $rule->min_amount === null ? null : (string) $rule->min_amount,
        ];
    }

    /**
     * Steps 1 to 3: recompute, check and hold under the wallet lock, allocate, status Processing.
     * The same Idempotency-Key returns the first request.
     */
    public function request(ResellerProfile $profile, User $user, string $walletCurrency, RequestType $type, ?string $amount, int $accountId, string $payoutCurrency, string $idempotencyKey): PayoutRequest
    {
        $key = hash('sha256', $profile->id.':'.$idempotencyKey);
        if (($existing = $this->byKey($key)) !== null) {
            return $existing;
        }

        try {
            $payout = DB::transaction(function () use ($profile, $walletCurrency, $type, $amount, $accountId, $payoutCurrency, $key): PayoutRequest {
                $wallet = ResellerWallet::query()->where('reseller_profile_id', $profile->id)->where('currency', $walletCurrency)->lockForUpdate()->first()
                    ?? $this->invalid('currency', __('payouts.no_wallet'));
                $q = $this->quote($profile, $walletCurrency, $type, $amount, $accountId, $payoutCurrency, $wallet);

                $payout = new PayoutRequest;
                $payout->forceFill([
                    'reseller_profile_id' => $profile->id,
                    'wallet_id' => $wallet->id,
                    'payout_account_id' => $q['account']->id,
                    'request_type' => $type,
                    'status' => Status::Processing,
                    'wallet_currency' => $walletCurrency,
                    'gross_amount' => $q['gross'],
                    'payout_currency' => $payoutCurrency,
                    'exchange_rate_id' => $q['rate_id'],
                    'exchange_rate' => $q['rate'],
                    'converted_amount' => $q['converted'],
                    'conversion_fee' => $q['conversion_fee'],
                    'payout_fee' => $q['payout_fee'],
                    'net_amount' => $q['net'],
                    'idempotency_key' => $key,
                ])->save();

                $this->allocate($payout, $profile, $walletCurrency, $q['gross']);
                $this->ledger->post($profile->id, $walletCurrency, Entry::PayoutReserved, 'available', 'reserved', $q['gross'],
                    "payout:{$payout->id}:reserved", ['payout_request_id' => $payout->id]);

                return $payout;
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->byKey($key) ?? throw $e; // a parallel request with the same key won
        }

        $this->audit->record('payouts.requested', $payout, after: ['gross' => (string) $payout->gross_amount, 'currency' => $walletCurrency, 'net' => (string) $payout->net_amount, 'payout_currency' => $payoutCurrency], actor: $user);
        PayoutRequested::dispatch($payout);

        return $payout;
    }

    /**
     * The request stored under this key, if any. Reads the database, so a second call may differ.
     *
     * @phpstan-impure
     */
    private function byKey(string $key): ?PayoutRequest
    {
        return PayoutRequest::query()->where('idempotency_key', $key)->first();
    }

    /** What is still unallocated on a commission: net − paid − active (reserved) allocations. */
    public function unallocated(int $commissionId, string $net, string $paid): string
    {
        $reserved = (string) DB::table('payout_request_items')->where('commission_id', $commissionId)->where('status', ItemStatus::Reserved->value)->sum('amount');

        return bcsub(bcsub($net, $paid, 2), $reserved, 2);
    }

    /** Oldest available commissions first (D-96); each allocation never takes a commission beyond its net (D-15). */
    private function allocate(PayoutRequest $payout, ResellerProfile $profile, string $currency, string $gross): void
    {
        $left = $gross;
        $commissions = DB::table('commissions')->where('reseller_profile_id', $profile->id)->where('currency', $currency)
            ->where('status', CommissionStatus::Available->value)->orderBy('available_at')->orderBy('id')
            ->lockForUpdate()->get(['id', 'net_amount', 'paid_amount']);

        foreach ($commissions as $c) {
            if (bccomp($left, '0', 2) <= 0) {
                break;
            }
            $free = $this->unallocated((int) $c->id, (string) $c->net_amount, (string) $c->paid_amount);
            if (bccomp($free, '0', 2) <= 0) {
                continue;
            }
            $take = bccomp($free, $left, 2) < 0 ? $free : $left;
            DB::table('payout_request_items')->insert([
                'payout_request_id' => $payout->id, 'commission_id' => $c->id, 'amount' => $take,
                'status' => ItemStatus::Reserved->value, 'created_at' => now(),
            ]);
            $left = bcsub($left, $take, 2);
        }
        // Any rest comes from corrections credited to the available balance (D-119), not from a commission.
    }

    private function invalid(string $field, string $message): never
    {
        throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: [$field => [$message]]);
    }
}
