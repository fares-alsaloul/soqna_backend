<?php

namespace Modules\Currency\Services;

use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Currency\Models\BaseExchangeRate;
use Modules\Currency\Models\Currency;
use Modules\Currency\Models\ExchangeRate;

/**
 * Base exchange rates (D-163). YER is the reference: staff enter, per currency, how many YER one unit is worth
 * ("1 USD = 1,600 YER"). Every pair is computed from these and written to exchange_rates, which stays the only
 * table the rest of the system reads (ExchangeRateService), so commissions, payouts and reports are unchanged.
 *
 * - X→YER = base(X); YER→X = 1 / base(X); X→Y = base(X) / base(Y). Rounded half-up to 12 decimal places.
 * - A pair between two non-YER currencies runs until the earlier of the two bases expires.
 * - Pairs already in force or in the past are never changed (D-16). Computed pairs that have not started yet are
 *   rebuilt after every save, so a scheduled rate always uses the latest other base (nothing has used them yet).
 */
class BaseExchangeRateService
{
    public const REFERENCE = 'YER';

    private const SCALE = 12;

    /** Above this change against the rate in force, the admin panel asks for confirmation. */
    public const LARGE_CHANGE_PERCENT = 20;

    public function __construct(private readonly AuditLogger $audit) {}

    /** The base rate of a currency in force at the moment, or null. */
    public function baseAt(string $currency, ?DateTimeInterface $at = null): ?BaseExchangeRate
    {
        $at = CarbonImmutable::instance($at ?? now());

        return BaseExchangeRate::query()
            ->where('currency', $currency)
            ->where('valid_from', '<=', $at)
            ->where('expires_at', '>', $at)
            ->orderByDesc('valid_from')->orderByDesc('id')
            ->first();
    }

    /** Active currencies other than YER: the ones that need a base rate. @return list<string> */
    public function baseCurrencies(): array
    {
        return Currency::query()->where('is_active', true)->where('code', '<>', self::REFERENCE)->orderBy('code')->pluck('code')->all();
    }

    /**
     * What saving this base rate would produce, without saving: every pair with its value and period, the rate
     * in force now for comparison, and warnings (no base for the other currency, a large change).
     *
     * @return array<string, mixed>
     */
    public function preview(string $currency, string $yerPerUnit, ?DateTimeInterface $validFrom, DateTimeInterface $expiresAt): array
    {
        [$validFrom, $expiresAt] = $this->validate($currency, $yerPerUnit, $validFrom, $expiresAt);
        $current = $this->baseAt($currency);
        $warnings = [];
        $change = null;
        if ($current !== null && bccomp((string) $current->yer_per_unit, '0', self::SCALE) > 0) {
            $change = bcmul(bcdiv(bcsub($yerPerUnit, (string) $current->yer_per_unit, self::SCALE + 4), (string) $current->yer_per_unit, self::SCALE + 4), '100', 2);
            if (abs((float) $change) > self::LARGE_CHANGE_PERCENT) {
                $warnings[] = ['code' => 'large_change', 'percent' => $change];
            }
        }

        $pairs = [];
        foreach ($this->pairsFor($currency, $yerPerUnit, $validFrom, $expiresAt, $warnings) as $pair) {
            $inForce = app(ExchangeRateService::class)->rateAt($pair['from'], $pair['to']);
            $pairs[] = [
                'from_currency' => $pair['from'],
                'to_currency' => $pair['to'],
                'rate' => $pair['rate'],
                'valid_from' => $validFrom->toIso8601String(),
                'expires_at' => $pair['expires_at']->toIso8601String(),
                'current_rate' => $inForce === null ? null : (string) $inForce->rate,
            ];
        }

        return [
            'currency' => $currency,
            'yer_per_unit' => $yerPerUnit,
            'current_yer_per_unit' => $current === null ? null : (string) $current->yer_per_unit,
            'change_percent' => $change,
            'valid_from' => $validFrom->toIso8601String(),
            'expires_at' => $expiresAt->toIso8601String(),
            'pairs' => $pairs,
            'warnings' => $warnings,
        ];
    }

    /** Saves a base rate and computes every pair from it. Audited. */
    public function save(string $currency, string $yerPerUnit, string $source, ?DateTimeInterface $validFrom, DateTimeInterface $expiresAt): BaseExchangeRate
    {
        [$validFrom, $expiresAt] = $this->validate($currency, $yerPerUnit, $validFrom, $expiresAt);
        $source = trim($source);
        if ($source === '') {
            throw $this->invalid(['source' => [__('validation.required', ['attribute' => 'source'])]]);
        }
        $before = $this->baseAt($currency, $validFrom);

        $base = DB::transaction(function () use ($currency, $yerPerUnit, $source, $validFrom, $expiresAt): BaseExchangeRate {
            // One writer at a time: two staff saving together cannot produce mixed pairs.
            Currency::query()->where('code', self::REFERENCE)->lockForUpdate()->first();

            if (BaseExchangeRate::query()->where('currency', $currency)->where('valid_from', $validFrom)->exists()) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'currency.rate_start_conflict');
            }

            $base = new BaseExchangeRate;
            $base->forceFill([
                'currency' => $currency,
                'yer_per_unit' => $yerPerUnit,
                'source' => $source,
                'valid_from' => $validFrom,
                'expires_at' => $expiresAt,
                'created_by' => Auth::id(),
                'created_at' => now(),
            ])->save();

            $this->rebuildFrom($validFrom);

            return $base;
        });

        $this->audit->record('base_exchange_rates.created', $base, before: [
            'currency' => $currency,
            'yer_per_unit' => $before === null ? null : (string) $before->yer_per_unit,
        ], after: [
            'currency' => $currency,
            'yer_per_unit' => (string) $base->yer_per_unit,
            'source' => $source,
            'valid_from' => $validFrom->toIso8601String(),
            'expires_at' => $expiresAt->toIso8601String(),
            'pairs' => $base->pairs()
                ->map(fn (ExchangeRate $r) => "{$r->from_currency}->{$r->to_currency}={$r->rate}")->all(),
        ]);

        return $base;
    }

    /**
     * Removes computed pairs that have not started and writes them again from every base rate that starts now or
     * later. Pairs in force or in the past are kept as they are.
     */
    private function rebuildFrom(CarbonImmutable $savedStart): void
    {
        $now = CarbonImmutable::now()->startOfSecond();
        ExchangeRate::query()->where('origin', ExchangeRate::ORIGIN_DERIVED)->where('valid_from', '>', $now)->delete();

        // The saved base may start a second before "now" (it was validated a moment ago): include it.
        $from = $savedStart->lessThan($now) ? $savedStart : $now;
        $bases = BaseExchangeRate::query()->where('valid_from', '>=', $from)->orderBy('valid_from')->orderBy('id')->get();
        foreach ($bases as $base) {
            $warnings = [];
            foreach ($this->pairsFor($base->currency, (string) $base->yer_per_unit, CarbonImmutable::instance($base->valid_from), CarbonImmutable::instance($base->expires_at), $warnings) as $pair) {
                $this->writePair($base, $pair);
            }
        }
    }

    /** @param  array{from: string, to: string, rate: string, expires_at: CarbonImmutable, cross: ?BaseExchangeRate}  $pair */
    private function writePair(BaseExchangeRate $base, array $pair): void
    {
        $exists = ExchangeRate::query()->where('from_currency', $pair['from'])->where('to_currency', $pair['to'])
            ->where('valid_from', $base->valid_from)->exists();
        if ($exists) {
            return; // same second as a row already written for this start: keep it
        }
        $row = new ExchangeRate;
        $row->forceFill([
            'from_currency' => $pair['from'],
            'to_currency' => $pair['to'],
            'rate' => $pair['rate'],
            'source' => $base->source,
            'origin' => ExchangeRate::ORIGIN_DERIVED,
            'base_exchange_rate_id' => $base->id,
            'cross_base_exchange_rate_id' => $pair['cross']?->id,
            'valid_from' => $base->valid_from,
            'expires_at' => $pair['expires_at'],
            'created_by' => $base->created_by,
            'created_at' => now(),
        ])->save();
    }

    /**
     * The pairs one base rate produces: with YER both ways, and with every other currency that has a base in force
     * at its start, both ways, until the earlier expiry.
     *
     * @param  list<array<string, mixed>>  $warnings
     * @return list<array{from: string, to: string, rate: string, expires_at: CarbonImmutable, cross: ?BaseExchangeRate}>
     */
    private function pairsFor(string $currency, string $value, CarbonImmutable $validFrom, CarbonImmutable $expiresAt, array &$warnings): array
    {
        $pairs = [
            ['from' => $currency, 'to' => self::REFERENCE, 'rate' => $this->rounded($value), 'expires_at' => $expiresAt, 'cross' => null],
            ['from' => self::REFERENCE, 'to' => $currency, 'rate' => $this->divide('1', $value), 'expires_at' => $expiresAt, 'cross' => null],
        ];
        foreach ($this->baseCurrencies() as $other) {
            if ($other === $currency) {
                continue;
            }
            $otherBase = $this->baseAt($other, $validFrom);
            if ($otherBase === null) {
                $warnings[] = ['code' => 'no_base', 'currency' => $other];

                continue;
            }
            $until = $otherBase->expires_at->lt($expiresAt) ? CarbonImmutable::instance($otherBase->expires_at) : $expiresAt;
            $otherValue = (string) $otherBase->yer_per_unit;
            $pairs[] = ['from' => $currency, 'to' => $other, 'rate' => $this->divide($value, $otherValue), 'expires_at' => $until, 'cross' => $otherBase];
            $pairs[] = ['from' => $other, 'to' => $currency, 'rate' => $this->divide($otherValue, $value), 'expires_at' => $until, 'cross' => $otherBase];
        }

        return $pairs;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function validate(string $currency, string $value, ?DateTimeInterface $validFrom, DateTimeInterface $expiresAt): array
    {
        $now = CarbonImmutable::now()->startOfSecond();
        $validFrom = $validFrom === null ? $now : CarbonImmutable::instance($validFrom)->startOfSecond();
        $expiresAt = CarbonImmutable::instance($expiresAt)->startOfSecond();

        $errors = [];
        if (! in_array($currency, $this->baseCurrencies(), true)) {
            $errors['currency'] = [__('currency.base_currency_invalid')];
        }
        if (! preg_match('/^\d{1,12}(\.\d{1,6})?$/', $value) || bccomp($value, '0', 6) <= 0) {
            $errors['yer_per_unit'] = [__('currency.rate_invalid')];
        }
        if ($validFrom->lessThan($now)) {
            $errors['valid_from'] = [__('currency.start_in_past')];
        }
        if ($expiresAt->lessThanOrEqualTo($validFrom)) {
            $errors['expires_at'] = [__('currency.expiry_before_start')];
        }
        if ($errors !== []) {
            throw $this->invalid($errors);
        }

        return [$validFrom, $expiresAt];
    }

    private function divide(string $a, string $b): string
    {
        return $this->rounded(bcdiv($a, $b, self::SCALE + 4));
    }

    private function rounded(string $v): string
    {
        return ExchangeRateService::round($v, self::SCALE);
    }

    /** @param  array<string, list<string>>  $errors */
    private function invalid(array $errors): ApiException
    {
        return new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: $errors);
    }
}
