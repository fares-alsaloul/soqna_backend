<?php

namespace Modules\Audit\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Records sensitive administrative actions (docs/architecture/02-backend.md §6):
 * who did what, on which record, with the values before and after.
 *
 * The only owner of audit writes (§3.2). Other modules depend on this interface.
 */
interface AuditLogger
{
    /**
     * @param  string  $action  stable action name, e.g. "payments.transfer.approved"
     * @param  array<string, mixed>  $before  values before the change (sensitive keys are masked)
     * @param  array<string, mixed>  $after  values after the change (sensitive keys are masked)
     * @param  array<string, mixed>  $meta  extra context, e.g. a rejection reason
     */
    public function record(
        string $action,
        ?Model $subject = null,
        array $before = [],
        array $after = [],
        ?Authenticatable $actor = null,
        array $meta = [],
    ): void;
}
