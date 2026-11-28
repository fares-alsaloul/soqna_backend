<?php

namespace Modules\Reports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Reports\Services\ReportService;
use Modules\Reports\Services\UnifiedView;

/**
 * GET /admin/reports/{report} and GET /admin/affiliate-stats (D-151 to D-153). Results are per currency; the
 * optional unified view needs explicit rates (convert_to + rates[XXX]= or rates=stored). Permissions per report
 * are on the routes.
 */
class ReportController extends Controller
{
    /** D-153: report => permission. */
    public const PERMISSIONS = [
        'sales' => 'reports.view',
        'orders' => 'reports.view',
        'top-products' => 'reports.view',
        'cancellations-returns' => 'reports.view',
        'commissions' => 'reports.finance',
        'payouts' => 'reports.finance',
        'finance' => 'reports.finance',
        'affiliate-stats' => 'affiliate_stats.view',
        'inventory' => 'inventory.view',
    ];

    private const DEFAULT_DAYS = 30;

    private const MAX_DAYS = 366;

    /** Reports with a per-currency money total that a unified view can convert. */
    private const UNIFIABLE = ['sales', 'commissions', 'payouts', 'finance'];

    public function __construct(
        private readonly ReportService $reports,
        private readonly UnifiedView $unified,
    ) {}

    public function show(Request $request, string $report): JsonResponse
    {
        $filters = $this->filters($request);
        $result = $this->reports->run($report, $filters);

        $unified = null;
        if ($request->filled('convert_to')) {
            if (! in_array($report, self::UNIFIABLE, true)) {
                throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'reports.not_unifiable', errors: ['convert_to' => [__('reports.not_unifiable')]]);
            }
            $unified = $this->unified->build($request->only(['convert_to', 'rates']), $result['totals']);
        }

        return ApiResponse::success([
            'report' => $report,
            'filters' => [
                'from' => $filters['from']->toIso8601String(), 'to' => $filters['to']->toIso8601String(),
                'currency' => $filters['currency'], 'category_id' => $filters['category_id'], 'reseller_id' => $filters['reseller_id'],
            ],
            'rows' => $result['rows'],
            'totals_by_currency' => $result['totals'] === [] ? null : $result['totals'],
            'unified' => $unified,
        ]);
    }

    public function affiliate(Request $request): JsonResponse
    {
        return $this->show($request, 'affiliate-stats');
    }

    /** @return array{from: CarbonImmutable, to: CarbonImmutable, currency: string|null, category_id: int|null, reseller_id: string|null, group_by: string|null, limit: int|null} */
    public function filters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'currency' => ['sometimes', 'string', 'size:3', Rule::exists('currencies', 'code')],
            'category_id' => ['sometimes', 'integer', 'min:1'],
            'reseller_id' => ['sometimes', 'string', 'size:26'],
            'group_by' => ['sometimes', Rule::in(['status', 'product', 'marketer'])],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
            'convert_to' => ['sometimes', 'string', 'size:3', Rule::exists('currencies', 'code')],
            'rates' => ['sometimes'],
            'rates.*' => ['sometimes', 'numeric', 'gt:0'],
        ]);
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'])->endOfDay() : CarbonImmutable::now()->endOfDay();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'])->startOfDay() : $to->subDays(self::DEFAULT_DAYS - 1)->startOfDay();
        if ($from->diffInDays($to) > self::MAX_DAYS) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'reports.period_too_long', ['days' => self::MAX_DAYS], errors: [
                'from' => [__('reports.period_too_long', ['days' => self::MAX_DAYS])],
            ]);
        }

        return [
            'from' => $from, 'to' => $to,
            'currency' => isset($data['currency']) ? strtoupper($data['currency']) : null,
            'category_id' => isset($data['category_id']) ? (int) $data['category_id'] : null,
            'reseller_id' => $data['reseller_id'] ?? null,
            'group_by' => $data['group_by'] ?? null,
            'limit' => isset($data['limit']) ? (int) $data['limit'] : null,
        ];
    }
}
