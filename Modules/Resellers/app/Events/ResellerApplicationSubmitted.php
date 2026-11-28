<?php

namespace Modules\Resellers\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Resellers\Models\ResellerApplication;

/** A marketer application was submitted or resubmitted (P11): reviewers are told in-app (D-128). Sent after commit. */
class ResellerApplicationSubmitted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly ResellerApplication $application) {}
}
