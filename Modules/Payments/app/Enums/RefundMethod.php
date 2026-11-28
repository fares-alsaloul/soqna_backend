<?php

namespace Modules\Payments\Enums;

/** Allowed values of refunds.method (CHECK constraint in the migration). */
enum RefundMethod: string
{
    case Cash = 'cash';
    case ManualTransfer = 'manual_transfer';
}
