<?php

namespace Modules\Orders\Enums;

/** Allowed values of orders.payment_method (CHECK constraint in the migration). */
enum OrderPaymentMethod: string
{
    case Cod = 'cod';
    case WalletTransfer = 'wallet_transfer';
}
