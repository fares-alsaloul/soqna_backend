<?php

namespace Modules\Currency\Services;

use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Currency\Models\Currency;
use Modules\Currency\Models\ExchangeRate;

/**
 * Documented exchange rates (D-16, D-27, BR-123, BR-124, BR-128, BR-129). The only place that converts money.
 *
 * - A rate means: 1 unit of `from` = `rate` units of `to`. Entered by hand with its source, start and expiry.
 * - The history is append-only. A rate is in force from valid_from until expires_at; when several overlap,
 *   the one that started last wins. No rate in force = no conversion (null), never an old rate (BR-124).
 * - Rounding: half-up to the target currency's decimal places (YER 0, SAR/USD 2).
 *
 * Used by CommissionRuleResolver for fixed commissions (D-98) and by reports in P20.
 *
 * Since D-163 pairs are computed from base rates (BaseExchangeRateService); record() stays for internal use
 * (computed pairs, tests) and no longer has an admin endpoint.
 */
class ExchangeRateService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function rateAt(string $from, string $to, ?DateTimeInterface $at = null): ?ExchangeRate
    {
        $at = CarbonImmutable::instance($at ?? now());

        return ExchangeRate::query()
            ->where('from_currency', $from)
            ->where('to_currency', $to)
            ->where('valid_from', '<=', $at)
            ->where('expires_at', '>', $at)
            ->orderByDesc('valid_from')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Converts and rounds. Same currency returns the amount as is (rate null).
     *
     * @return array{amount: string, rate: string|null, rate_id: int|null}|null null when no rate is in force
     */
    public function convert(string $amount, string $from, string $to, ?DateTimeInterface $at = null): ?array
    {
        $decimals = $this->decimals($to);

        if ($from === $to) {
            return ['amount' => self::round($amount, $decimals), 'rate' => null, 'rate_id' => null];
        }

        $rate = $this->rateAt($from, $to, $at);
        if ($rate === null) {
            return null;
        }

        return [
            'amount' => self::round(bcmul($amount, (string) $rate->rate, 12), $decimals),
            'rate' => (string) $rate->rate,
            'rate_id' => $rate->id,
        ];
    }

    /** Adds a rate (now or scheduled). Existing rates are never edited. */
    public function record(string $from, string $to, string $rate, string $source, ?DateTimeInterface $validFrom, DateTimeInterface $expiresAt): ExchangeRate
    {
        $now = CarbonImmutable::now()->startOfSecond();
        $validFrom = $validFrom === null ? $now : CarbonImmutable::instance($validFrom)->startOfSecond();
        $expiresAt = CarbonImmutable::instance($expiresAt)->startOfSecond();

        $errors = [];
        foreach (['from_currency' => $from, 'to_currency' => $to] as $field => $code) {
            if (! Currency::query()->where('code', $code)->where('is_active', true)->exists()) {
                $errors[$field] = [__('currency.not_active')];
            }
        }
        if ($from === $to) {
            $errors['to_currency'] = [__('currency.same_currency')];
        }
        if (! preg_match('/^\d{1,12}(\.\d{1,12})?$/', $rate) || bccomp($rate, '0', 12) <= 0) {
            $errors['rate'] = [__('currency.rate_invalid')];
        }
        if ($validFrom->lessThan($now)) {
            $errors['valid_from'] = [__('currency.start_in_past')];
        }
        if ($expiresAt->lessThanOrEqualTo($validFrom)) {
            $errors['expires_at'] = [__('currency.expiry_before_start')];
        }
        if ($errors !== []) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: $errors);
        }

        $before = $this->rateAt($from, $to, $validFrom);

        try {
            $record = new ExchangeRate;
            $record->forceFill([
                'from_currency' => $from,
                'to_currency' => $to,
                'rate' => $rate,
                'source' => $source,
                'valid_from' => $validFrom,
                'expires_at' => $expiresAt,
                'created_by' => Auth::id(),
            ])->save();
        } catch (QueryException $e) {
            if (ExchangeRate::query()->where('from_currency', $from)->where('to_currency', $to)->where('valid_from', $validFrom)->exists()) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'currency.rate_start_conflict');
            }
            throw $e;
        }

        $this->audit->record('exchange_rates.created', $record, before: [
            'pair' => "{$from}->{$to}", 'rate' => $before?->rate, 'expires_at' => $before?->expires_at->toIso8601String(),
        ], after: [
            'pair' => "{$from}->{$to}", 'rate' => $record->rate, 'source' => $source,
            'valid_from' => $validFrom->toIso8601String(), 'expires_at' => $expiresAt->toIso8601String(),
        ]);

        return $record;
    }

    /** Half-up rounding of a non-negative decimal string. */
    public static function round(string $amount, int $decimals): string
    {
        $half = '0.'.str_repeat('0', $decimals).'5';

        return bcadd(bcadd($amount, $half, $decimals + 1), '0', $decimals);
    }

    private function decimals(string $currency): int
    {
        return (int) (Currency::query()->where('code', $currency)->value('decimal_places') ?? 2);
    }
}
