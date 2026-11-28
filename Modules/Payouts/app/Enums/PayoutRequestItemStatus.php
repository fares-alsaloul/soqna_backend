<?php

namespace Modules\Payouts\Enums;

/** Allowed values of payout_request_items.status (CHECK constraint in the migration). */
enum PayoutRequestItemStatus: string
{
    case Reserved = 'reserved';
    case Released = 'released';
    case Paid = 'paid';
}
