<?php

namespace Modules\Resellers\Enums;

/** Allowed values of reseller_applications.status (CHECK constraint in the migration). */
enum ResellerApplicationStatus: string
{
    case Pending = 'pending';
    case ChangesRequested = 'changes_requested';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
