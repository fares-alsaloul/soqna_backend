<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Modules\Currency\Http\Controllers\Admin\CurrencyController;
use Modules\Currency\Models\Currency;
use Modules\Settings\Http\Controllers\Admin\LanguageController;
use Modules\Settings\Models\Language;
use Modules\Settings\Services\StoreSettings;

/**
 * GET /app-config (D-155): what the app needs at start, public. Minimum supported versions, maintenance mode,
 * and the active languages and currencies. Nothing secret.
 */
class AppConfigController extends Controller
{
    public function __construct(private readonly StoreSettings $settings) {}

    public function show(): JsonResponse
    {
        $maintenance = $this->settings->raw('app.maintenance');
        $locale = in_array(app()->getLocale(), ['ar', 'en'], true) ? app()->getLocale() : 'ar';
        $message = is_array($maintenance) && is_array($maintenance['message'] ?? null)
            ? ($maintenance['message'][$locale] ?? $maintenance['message']['ar'] ?? null)
            : null;

        return ApiResponse::success([
            'min_version' => [
                'android' => $this->settings->string('app.min_version_android'),
                'ios' => $this->settings->string('app.min_version_ios'),
            ],
            'maintenance' => [
                'enabled' => is_array($maintenance) && ($maintenance['enabled'] ?? false) === true,
                'message' => $message,
            ],
            'default_language' => LanguageController::PRIMARY,
            'languages' => Language::query()->where('is_active', true)->orderBy('sort_order')->orderBy('code')->get()
                ->map(fn (Language $l): array => LanguageController::present($l))->all(),
            'default_currency' => CurrencyController::BASE,
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->get()
                ->map(fn (Currency $c): array => CurrencyController::present($c))->all(),
        ]);
    }
}
