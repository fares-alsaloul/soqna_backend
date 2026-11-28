<?php

namespace Modules\Payments\Enums;

/** Allowed values of refunds.status (CHECK constraint in the migration). */
enum RefundStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
}
