<?php

namespace Modules\Settings\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Settings\Models\Language;

/** Languages (D-155), permission settings.manage. Arabic is the primary language and stays active. */
class LanguageController extends Controller
{
    public const PRIMARY = 'ar';

    public function __construct(private readonly AuditLogger $audit) {}

    /** GET /admin/languages */
    public function index(): JsonResponse
    {
        return ApiResponse::success(Language::query()->orderBy('sort_order')->orderBy('code')->get()->map(fn (Language $l): array => self::present($l))->all());
    }

    /** PATCH /admin/languages/{code}: {"is_active": bool} */
    public function update(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $language = Language::query()->find($code) ?? throw ApiException::fromCode(ErrorCode::NotFound);
        if ($language->code === self::PRIMARY && ! $data['is_active']) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'settings.primary_language');
        }
        $before = (bool) $language->is_active;
        if ($before !== (bool) $data['is_active']) {
            $language->forceFill(['is_active' => (bool) $data['is_active']])->save();
            /** @var User $staff */
            $staff = $request->user();
            $this->audit->record('settings.language_updated', null, before: ['code' => $language->code, 'is_active' => $before], after: ['code' => $language->code, 'is_active' => (bool) $data['is_active']], actor: $staff);
        }

        return ApiResponse::success(self::present($language));
    }

    /** @return array<string, mixed> */
    public static function present(Language $language): array
    {
        return [
            'code' => $language->code,
            'name' => $language->name,
            'native_name' => $language->native_name,
            'direction' => $language->direction->value,
            'is_active' => (bool) $language->is_active,
        ];
    }
}
