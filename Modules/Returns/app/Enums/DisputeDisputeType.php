<?php

namespace Modules\Returns\Enums;

/** Allowed values of disputes.dispute_type (CHECK constraint in the migration). */
enum DisputeDisputeType: string
{
    case Return = 'return';
    case Complaint = 'complaint';
    case RefundRequest = 'refund_request';
    case Financial = 'financial';
}
