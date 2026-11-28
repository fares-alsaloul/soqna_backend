<?php

namespace Modules\Reports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Reports\Services\DashboardService;
use Modules\Resellers\Services\ResellerEligibility;

/** Admin dashboard (reports.view) and the marketer dashboard (an active marketer's own data). */
class DashboardController extends Controller
{
    private const DEFAULT_DAYS = 30;

    private const MAX_DAYS = 366;

    public function __construct(
        private readonly DashboardService $dashboard,
        private readonly ResellerEligibility $eligibility,
    ) {}

    /** GET /admin/dashboard?from=&to= (default the last 30 days). */
    public function admin(Request $request): JsonResponse
    {
        [$from, $to] = $this->period($request);

        return ApiResponse::success($this->dashboard->admin($from, $to));
    }

    /** GET /reseller/dashboard?from=&to= */
    public function marketer(Request $request): JsonResponse
    {
        [$from, $to] = $this->period($request);
        /** @var User $user */
        $user = $request->user();
        $profile = $this->eligibility->activeProfile($user) ?? throw ApiException::fromCode(ErrorCode::Forbidden);

        return ApiResponse::success($this->dashboard->marketer($profile->id, $from, $to));
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function period(Request $request): array
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'])->endOfDay() : CarbonImmutable::now()->endOfDay();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'])->startOfDay() : $to->subDays(self::DEFAULT_DAYS - 1)->startOfDay();
        if ($from->diffInDays($to) > self::MAX_DAYS) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'reports.period_too_long', ['days' => self::MAX_DAYS], errors: [
                'from' => [__('reports.period_too_long', ['days' => self::MAX_DAYS])],
            ]);
        }

        return [$from, $to];
    }
}
