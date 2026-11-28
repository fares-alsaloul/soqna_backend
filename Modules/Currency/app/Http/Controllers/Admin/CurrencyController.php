<?php

namespace Modules\Currency\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Currency\Models\Currency;

/**
 * Currencies (D-155), permission settings.manage. YER is the base currency (D-28) and stays active. A deactivated
 * currency is no longer offered for display or new orders; existing orders keep their currency.
 */
class CurrencyController extends Controller
{
    public const BASE = 'YER';

    public function __construct(private readonly AuditLogger $audit) {}

    /** GET /admin/currencies */
    public function index(): JsonResponse
    {
        return ApiResponse::success(Currency::query()->orderBy('code')->get()->map(fn (Currency $c): array => self::present($c))->all());
    }

    /** PATCH /admin/currencies/{code}: {"is_active": bool} */
    public function update(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $currency = Currency::query()->where('code', strtoupper($code))->first() ?? throw ApiException::fromCode(ErrorCode::NotFound);
        if ($currency->code === self::BASE && ! $data['is_active']) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'settings.base_currency');
        }
        $before = (bool) $currency->is_active;
        if ($before !== (bool) $data['is_active']) {
            $currency->forceFill(['is_active' => (bool) $data['is_active']])->save();
            /** @var User $staff */
            $staff = $request->user();
            $this->audit->record('settings.currency_updated', null, before: ['code' => $currency->code, 'is_active' => $before], after: ['code' => $currency->code, 'is_active' => (bool) $data['is_active']], actor: $staff);
        }

        return ApiResponse::success(self::present($currency));
    }

    /** @return array<string, mixed> */
    public static function present(Currency $currency): array
    {
        return [
            'code' => $currency->code,
            'name' => $currency->name,
            'symbol' => $currency->symbol,
            'decimal_places' => $currency->decimal_places,
            'is_active' => (bool) $currency->is_active,
        ];
    }
}
