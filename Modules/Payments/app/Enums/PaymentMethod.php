<?php

namespace Modules\Payments\Enums;

/** Allowed values of payments.method (CHECK constraint in the migration). */
enum PaymentMethod: string
{
    case Cod = 'cod';
    case WalletTransfer = 'wallet_transfer';
}
