<?php

namespace Modules\Returns\Enums;

/** Allowed values of returns.status (CHECK constraint in the migration). */
enum ReturnRequestStatus: string
{
    case Requested = 'requested';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Received = 'received';
    case Refunded = 'refunded';
}
