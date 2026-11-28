<?php

namespace Modules\Payouts\Enums;

/** Allowed values of payout_requests.status (CHECK constraint in the migration). */
enum PayoutRequestStatus: string
{
    case Processing = 'processing';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Paid = 'paid';
    case Failed = 'failed';
}
