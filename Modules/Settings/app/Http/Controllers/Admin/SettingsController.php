<?php

namespace Modules\Settings\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Settings\Services\SettingsService;

/** System settings (D-155), permission settings.manage. No secret is ever returned. */
class SettingsController extends Controller
{
    public function __construct(private readonly SettingsService $settings) {}

    /** GET /admin/settings */
    public function show(): JsonResponse
    {
        return ApiResponse::success(['settings' => $this->settings->all(), 'policies' => $this->settings->policies()]);
    }

    /** PATCH /admin/settings: {"settings": {"key": value, …}}; every key validated, audited. */
    public function update(Request $request): JsonResponse
    {
        $request->validate(['settings' => ['required', 'array', 'min:1', 'max:50']]);
        /** @var User $staff */
        $staff = $request->user();
        // Read the raw JSON object: setting keys contain dots, so they are never used as validation paths.
        /** @var array<string, mixed> $changes */
        $changes = (array) $request->json('settings', []);
        $changed = $this->settings->update($changes, $staff);

        return ApiResponse::success(['changed' => $changed, 'settings' => $this->settings->all(), 'policies' => $this->settings->policies()]);
    }
}
