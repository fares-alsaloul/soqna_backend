<?php

namespace Modules\Audit\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Audit\Models\AuditLog;

/**
 * GET /admin/audit-logs (P20 task 7), permission audit.view (system admin by default). Read only: there is no
 * route to change or delete an audit row. The IP is stored hashed and is not returned.
 */
class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'action' => ['sometimes', 'string', 'max:100', 'regex:/^[a-z0-9_.]+$/'],
            'actor_id' => ['sometimes', 'integer', 'min:1'],
            'subject_type' => ['sometimes', 'string', 'max:100'],
            'subject_id' => ['sometimes', 'integer', 'min:1'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AuditLog::query()->with('actor:id,name')->orderByDesc('id');
        if (isset($filters['action'])) {
            // "reels." matches every reels action; a full name matches one.
            str_ends_with($filters['action'], '.')
                ? $query->where('action', 'like', addcslashes($filters['action'], '%_\\').'%')
                : $query->where('action', $filters['action']);
        }
        foreach (['actor_id', 'subject_type', 'subject_id'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }
        if (isset($filters['from'])) {
            $query->where('created_at', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->where('created_at', '<=', $filters['to']);
        }

        $page = $query->paginate((int) ($filters['per_page'] ?? 50));
        $page->getCollection()->transform(fn (AuditLog $log): array => [
            'id' => $log->id,
            'action' => $log->action,
            'subject_type' => $log->subject_type,
            'subject_id' => $log->subject_id,
            'actor' => $log->actor === null ? null : ['id' => $log->actor->id, 'name' => $log->actor->name],
            'old_values' => $log->old_values,
            'new_values' => $log->new_values,
            'created_at' => $log->created_at->toIso8601String(),
        ]);

        return ApiResponse::success(JsonResource::collection($page));
    }
}
