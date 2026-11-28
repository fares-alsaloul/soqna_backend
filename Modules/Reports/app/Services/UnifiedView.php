<?php

namespace Modules\Reports\Services;

use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Modules\Currency\Services\ExchangeRateService;

/**
 * The optional unified view of a report (D-152). Results stay per currency; a unified total is added only with an
 * explicit rate for every currency: given in the request (rates[SAR]=150), or rates=stored for the rate in force,
 * through the existing ExchangeRateService (D-05, not rebuilt). Each rate used is stated: value, source and date.
 * Without a rate for a currency the request is refused (422): currencies are never summed without one.
 */
class UnifiedView
{
    public function __construct(private readonly ExchangeRateService $rates) {}

    /**
     * @param  array<string, mixed>  $input  convert_to and rates from the request
     * @param  array<string, string>  $totals  currency => amount (already per currency)
     * @return array<string, mixed>|null null when no unified view was asked for
     */
    public function build(array $input, array $totals): ?array
    {
        $to = isset($input['convert_to']) ? strtoupper((string) $input['convert_to']) : null;
        if ($to === null) {
            return null;
        }
        $given = $input['rates'] ?? null;
        $stored = $given === 'stored';
        if (! $stored && ! is_array($given)) {
            throw $this->missing(array_values(array_diff(array_keys($totals), [$to])));
        }

        $sum = '0';
        $used = [];
        $missing = [];
        foreach ($totals as $currency => $amount) {
            if ($currency === $to) {
                $sum = bcadd($sum, (string) $amount, 2);

                continue;
            }
            if ($stored) {
                $rate = $this->rates->rateAt($currency, $to);
                if ($rate === null) {
                    $missing[] = $currency;

                    continue;
                }
                $value = (string) $rate->rate;
                $used[] = ['from' => $currency, 'to' => $to, 'rate' => $value, 'source' => $rate->source, 'date' => $rate->valid_from->toIso8601String(), 'exchange_rate_id' => $rate->id];
            } else {
                $value = $given[$currency] ?? null;
                if (! is_numeric($value) || bccomp((string) $value, '0', 8) <= 0) {
                    $missing[] = $currency;

                    continue;
                }
                $value = (string) $value;
                $used[] = ['from' => $currency, 'to' => $to, 'rate' => $value, 'source' => 'request', 'date' => now()->toIso8601String(), 'exchange_rate_id' => null];
            }
            $sum = bcadd($sum, bcmul((string) $amount, $value, 8), 8);
        }
        if ($missing !== []) {
            throw $this->missing($missing);
        }

        return ['currency' => $to, 'total' => bcadd($sum, '0', 2), 'rates' => $used];
    }

    /** @param  list<string>  $currencies */
    private function missing(array $currencies): ApiException
    {
        return new ApiException(ErrorCode::ValidationFailed->value, 422, 'reports.rate_required', ['currencies' => implode(', ', $currencies)], errors: [
            'rates' => [__('reports.rate_required', ['currencies' => implode(', ', $currencies)])],
        ]);
    }
}
