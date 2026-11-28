<?php

namespace Modules\Payments\Enums;

/** Allowed values of payment_transfer_attempts.status (CHECK constraint in the migration). */
enum PaymentTransferAttemptStatus: string
{
    case PendingVerification = 'pending_verification';
    case Verified = 'verified';
    case Rejected = 'rejected';
}
