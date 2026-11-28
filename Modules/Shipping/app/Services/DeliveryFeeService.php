<?php

namespace Modules\Shipping\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Currency\Models\Currency;
use Modules\Shipping\Models\DeliveryZone;
use Modules\Shipping\Models\DeliveryZoneFee;

/**
 * Delivery fees per zone and currency (D-29, BR-146). Entered by hand per currency, never converted (like prices,
 * D-28). Append-only history: a fee runs from starts_at until the next fee of the same zone and currency starts.
 * A zone with no fee in a currency cannot be delivered to in that currency (DELIVERY_ZONE_NOT_SUPPORTED).
 */
class DeliveryFeeService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function feeFor(DeliveryZone $zone, string $currency, ?DateTimeInterface $at = null): ?DeliveryZoneFee
    {
        if (! $zone->is_active) {
            return null;
        }

        return DeliveryZoneFee::query()
            ->where('delivery_zone_id', $zone->id)
            ->where('currency', $currency)
            ->where('starts_at', '<=', CarbonImmutable::instance($at ?? now()))
            ->orderByDesc('starts_at')
            ->first();
    }

    public function requireFee(DeliveryZone $zone, string $currency, ?DateTimeInterface $at = null): DeliveryZoneFee
    {
        return $this->feeFor($zone, $currency, $at)
            ?? throw new ApiException('DELIVERY_ZONE_NOT_SUPPORTED', 422, 'shipping.zone_not_supported');
    }

    public function setFee(DeliveryZone $zone, string $currency, string $amount, ?DateTimeInterface $startsAt, User $actor): DeliveryZoneFee
    {
        $now = CarbonImmutable::now()->startOfSecond();
        $startsAt = $startsAt === null ? $now : CarbonImmutable::instance($startsAt)->startOfSecond();
        $record = Currency::query()->where('code', $currency)->where('is_active', true)->first();

        $errors = [];
        if ($record === null) {
            $errors['currency'] = [__('catalog.currency_not_active')];
        } else {
            $decimals = (int) $record->decimal_places;
            $pattern = $decimals > 0 ? '/^\d{1,16}(\.\d{1,'.$decimals.'})?$/' : '/^\d{1,16}$/';
            if (! preg_match($pattern, $amount)) {
                $errors['amount'] = [__('shipping.fee_invalid', ['decimals' => $decimals])];
            }
        }
        if ($startsAt->lessThan($now)) {
            $errors['starts_at'] = [__('catalog.price_start_in_past')];
        }
        if ($errors !== []) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: $errors);
        }

        $fee = DB::transaction(function () use ($zone, $currency, $amount, $startsAt, $actor): DeliveryZoneFee {
            DeliveryZone::query()->whereKey($zone->id)->lockForUpdate()->first();
            if (DeliveryZoneFee::query()->where('delivery_zone_id', $zone->id)->where('currency', $currency)->where('starts_at', $startsAt)->exists()) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'catalog.price_period_conflict');
            }

            $fee = new DeliveryZoneFee;
            $fee->forceFill([
                'delivery_zone_id' => $zone->id, 'currency' => $currency, 'amount' => $amount,
                'starts_at' => $startsAt, 'created_by' => $actor->id,
            ])->save();

            return $fee;
        });

        $this->audit->record('delivery_zones.fee_created', $zone, after: [
            'currency' => $currency, 'amount' => $fee->amount, 'starts_at' => $fee->starts_at->toIso8601String(),
        ], actor: $actor);

        return $fee;
    }

    /**
     * Current fee per active currency, for listings.
     *
     * @return list<array{amount: string, currency: string}>
     */
    public function currentFees(DeliveryZone $zone): array
    {
        $fees = [];
        foreach (Currency::query()->where('is_active', true)->orderBy('code')->pluck('code') as $code) {
            $fee = $this->feeFor($zone, (string) $code);
            if ($fee !== null) {
                $fees[] = ['amount' => (string) $fee->amount, 'currency' => (string) $code];
            }
        }

        return $fees;
    }
}
