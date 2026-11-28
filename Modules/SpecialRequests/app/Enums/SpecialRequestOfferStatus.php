<?php

namespace Modules\SpecialRequests\Enums;

/** Allowed values of special_request_offers.status (CHECK constraint in the migration). */
enum SpecialRequestOfferStatus: string
{
    case Sent = 'sent';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Expired = 'expired';
}
