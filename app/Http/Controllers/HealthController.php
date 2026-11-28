<?php

namespace App\Http\Controllers;

use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * GET /api/v1/health — application and database status in the unified envelope.
 * Returns 503 when the database is unreachable, without exposing connection details.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $database = 'ok';

        try {
            DB::connection()->select('SELECT 1');
        } catch (Throwable $e) {
            $database = 'unavailable';
            Log::warning('Health check: database unavailable', ['exception' => $e::class]);
        }

        $healthy = $database === 'ok';

        return ApiResponse::success(
            data: [
                'status' => $healthy ? 'ok' : 'degraded',
                'app' => 'ok',
                'database' => $database,
                'time' => now()->toIso8601String(),
            ],
            message: __($healthy ? 'messages.health.ok' : 'messages.health.degraded'),
            status: $healthy ? 200 : 503,
        );
    }
}
