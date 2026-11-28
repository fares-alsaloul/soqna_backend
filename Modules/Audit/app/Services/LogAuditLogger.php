<?php

namespace Modules\Audit\Services;

use App\Logging\RedactSensitiveData;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Modules\Audit\Contracts\AuditLogger;

/**
 * P06 implementation: writes audit entries to the "audit" log channel.
 *
 * The audit_logs table is created in P07; a database implementation then
 * replaces this binding without changing callers. Client IP is stored hashed (§6).
 */
class LogAuditLogger implements AuditLogger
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

        Log::channel('audit')->info($action, [
            'actor_id' => $actor?->getAuthIdentifier(),
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'before' => $this->redactor->redact($before),
            'after' => $this->redactor->redact($after),
            'meta' => $this->redactor->redact($meta),
            'ip_hash' => $ip === null ? null : hash_hmac('sha256', $ip, (string) config('app.key')),
        ]);
    }
}
