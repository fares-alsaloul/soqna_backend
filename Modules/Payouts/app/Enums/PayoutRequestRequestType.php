<?php

namespace Modules\Payouts\Enums;

/** Allowed values of payout_requests.request_type (CHECK constraint in the migration). */
enum PayoutRequestRequestType: string
{
    case Full = 'full';
    case Partial = 'partial';
}
