<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Settings\Services\SupportContent;

/** Help, FAQ and WhatsApp support (D-37, D-137): public reading, editing with settings.manage. No tickets. */
class SupportController extends Controller
{
    public function __construct(private readonly SupportContent $support) {}

    /** GET /support: in the request language (ar or en), Arabic as the fallback. */
    public function show(): JsonResponse
    {
        $locale = in_array(app()->getLocale(), ['ar', 'en'], true) ? app()->getLocale() : 'ar';

        return ApiResponse::success($this->support->forReader($locale));
    }

    /** GET /admin/support: both languages as stored. */
    public function adminShow(): JsonResponse
    {
        return ApiResponse::success($this->support->raw());
    }

    /** PUT /admin/support: any of whatsapp, faq, pages; null clears it. Audited. */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'whatsapp' => ['sometimes', 'nullable', 'string', 'regex:/^\+[1-9]\d{7,14}$/'],
            'faq' => ['sometimes', 'nullable', 'array', 'max:100'],
            'faq.*.question' => ['required_with:faq', 'array'],
            'faq.*.answer' => ['required_with:faq', 'array'],
            'pages' => ['sometimes', 'nullable', 'array', 'max:20'],
            'pages.*.slug' => ['required_with:pages', 'string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'],
            'pages.*.title' => ['required_with:pages', 'array'],
            'pages.*.body' => ['required_with:pages', 'array'],
        ]);
        /** @var User $staff */
        $staff = $request->user();

        $this->support->update($data, $staff);

        return ApiResponse::success($this->support->raw());
    }
}
