<?php

namespace Modules\Commissions\Enums;

/** Allowed values of commissions.status (CHECK constraint in the migration). */
enum CommissionStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Available = 'available';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
    case Reversed = 'reversed';
}
