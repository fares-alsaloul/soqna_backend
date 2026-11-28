<?php

namespace Modules\Reports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Files\Models\PrivateFile;
use Modules\Reports\Jobs\GenerateReportExport;

/**
 * CSV exports through the queue (D-154). The export route carries the report's own permission; the status and
 * the short-lived signed link are for the requester only. Requesting and downloading are audited.
 */
class ReportExportController extends Controller
{
    private const LINK_MINUTES = 5;

    public function __construct(
        private readonly ReportController $reports,
        private readonly AuditLogger $audit,
    ) {}

    /** POST /admin/reports/{report}/exports: 202 with the export id. */
    public function store(Request $request, string $report): JsonResponse
    {
        $filters = $this->reports->filters($request);
        /** @var User $staff */
        $staff = $request->user();
        $id = Str::lower((string) Str::ulid());
        $ttl = now()->addHours((int) config('souqna.reports.export_ttl_hours', 24));

        Cache::put(GenerateReportExport::cacheKey($id), ['status' => 'queued', 'report' => $report, 'user_id' => $staff->id, 'file_id' => null, 'error' => null], $ttl);
        $filters['from'] = $filters['from']->toIso8601String();
        $filters['to'] = $filters['to']->toIso8601String();
        GenerateReportExport::dispatch($id, $report, $filters, $staff->id);
        $this->audit->record('reports.export_requested', null, after: ['report' => $report, 'export_id' => $id, 'filters' => $filters], actor: $staff);

        return ApiResponse::success(['id' => $id, 'report' => $report, 'status' => 'queued'], status: 202);
    }

    public function storeAffiliate(Request $request): JsonResponse
    {
        return $this->store($request, 'affiliate-stats');
    }

    /** GET /admin/report-exports/{exportId}: status, and a signed link once ready. */
    public function show(Request $request, string $exportId): JsonResponse
    {
        /** @var User $staff */
        $staff = $request->user();
        $state = Cache::get(GenerateReportExport::cacheKey($exportId));
        if (! is_array($state) || ($state['user_id'] ?? null) !== $staff->id) {
            throw ApiException::fromCode(ErrorCode::NotFound);
        }

        $out = ['id' => $exportId, 'report' => $state['report'], 'status' => $state['status'], 'download' => null];
        if ($state['status'] === 'ready' && ($file = PrivateFile::query()->find($state['file_id'])) !== null) {
            $expiresAt = now()->addMinutes(self::LINK_MINUTES);
            $out['download'] = [
                'url' => Storage::disk($file->disk)->temporaryUrl($file->path, $expiresAt, ['ResponseContentDisposition' => 'attachment; filename="'.$file->original_name.'"']),
                'file_name' => $file->original_name,
                'size_bytes' => (int) $file->size_bytes,
                'expires_at' => $expiresAt->toIso8601String(),
            ];
            $this->audit->record('reports.export_downloaded', $file, after: ['export_id' => $exportId, 'report' => $state['report']], actor: $staff);
        }

        return ApiResponse::success($out);
    }
}
