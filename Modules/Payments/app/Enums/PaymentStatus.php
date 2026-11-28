<?php

namespace Modules\Payments\Enums;

/** Allowed values of payments.status (CHECK constraint in the migration). */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case PendingVerification = 'pending_verification';
    case Paid = 'paid';
    case Voided = 'voided';
    case Failed = 'failed';
    case Expired = 'expired';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';
}
