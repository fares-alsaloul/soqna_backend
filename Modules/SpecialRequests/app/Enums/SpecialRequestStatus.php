<?php

namespace Modules\SpecialRequests\Enums;

/** Allowed values of special_requests.status (CHECK constraint in the migration). */
enum SpecialRequestStatus: string
{
    case Submitted = 'submitted';
    case InReview = 'in_review';
    case Offered = 'offered';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Expired = 'expired';
    case Unavailable = 'unavailable';
    case Fulfilled = 'fulfilled';
    case Cancelled = 'cancelled';
}
