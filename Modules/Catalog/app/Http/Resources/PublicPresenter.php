<?php

namespace Modules\Catalog\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Modules\Catalog\Services\PricingService;
use Modules\Currency\Models\Currency;
use Modules\Inventory\Services\StockAvailability;

/**
 * Shared helpers for the public catalog resources: translation fallback, money and image URLs.
 * The display currency is put on the request by the controller (attribute "catalog.currency").
 */
final class PublicPresenter
{
    public const CURRENCY_ATTRIBUTE = 'catalog.currency';

    /**
     * The translation in the request locale, else Arabic (the required language, D-43).
     *
     * @param  Collection<int, covariant \Illuminate\Database\Eloquent\Model>  $translations
     */
    public static function translation(Collection $translations): mixed
    {
        return $translations->firstWhere('locale', app()->getLocale()) ?? $translations->firstWhere('locale', 'ar');
    }

    /** @return array{amount: string, currency: string}|null */
    public static function money(Request $request, mixed $amount): ?array
    {
        $currency = $request->attributes->get(self::CURRENCY_ATTRIBUTE);
        if (! $currency instanceof Currency || $amount === null) {
            return null;
        }

        return [
            'amount' => bcadd((string) $amount, '0', (int) $currency->decimal_places),
            'currency' => $currency->code,
        ];
    }

    /**
     * D-165: while a discount runs, the regular price to strike through and the whole-number percentage off,
     * from the `current_price` and `regular_price` columns. Both null without a discount.
     *
     * @return array{compare_at_price: array{amount: string, currency: string}|null, discount_percent: int|null}
     */
    public static function discount(Request $request, mixed $paid, mixed $regular): array
    {
        $percent = PricingService::discountPercent(
            $regular === null ? null : (string) $regular,
            $paid === null ? null : (string) $paid,
        );

        return [
            'compare_at_price' => $percent === null ? null : self::money($request, $regular),
            'discount_percent' => $percent,
        ];
    }

    /** in_stock / limited / out_of_stock from the `available_units` column; never the number itself. */
    public static function availability(mixed $availableUnits): string
    {
        return app(StockAvailability::class)->status((int) $availableUnits);
    }

    public static function url(?string $path): ?string
    {
        return $path === null ? null : Storage::disk((string) config('souqna.catalog.images.disk'))->url($path);
    }
}
