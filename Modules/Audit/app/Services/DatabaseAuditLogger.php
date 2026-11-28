<?php

namespace Modules\Audit\Services;

use App\Logging\RedactSensitiveData;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Audit\Models\AuditLog;

/**
 * Writes audit entries to the audit_logs table (P08; replaces the P06 file-only LogAuditLogger).
 * Values are masked with the log redaction rules, and the client IP is stored only as an HMAC (§6).
 */
class DatabaseAuditLogger implements AuditLogger
{
    public function __construct(private readonly RedactSensitiveData $redactor) {}

    public function record(
        string $action,
        ?Model $subject = null,
        array $before = [],
        array $after = [],
        ?Authenticatable $actor = null,
        array $meta = [],
    ): void {
        $actor ??= Auth::user();
        $ip = request()->ip();
        $after = $meta === [] ? $after : [...$after, '_meta' => $meta];

        $entry = new AuditLog;
        $entry->forceFill([
            'actor_id' => $actor?->getAuthIdentifier(),
            'action' => $action,
            'subject_type' => $subject?->getMorphClass() ?? 'auth',
            'subject_id' => $subject?->getKey(),
            'old_values' => $before === [] ? null : $this->redactor->redact($before),
            'new_values' => $after === [] ? null : $this->redactor->redact($after),
            'ip_hash' => $ip === null ? null : hash_hmac('sha256', $ip, (string) config('app.key')),
        ])->save();
    }
}
