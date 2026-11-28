<?php

namespace Modules\Payouts\Enums;

/** Allowed values of reseller_payout_accounts.method_type (CHECK constraint in the migration). */
enum ResellerPayoutAccountMethodType: string
{
    case Bank = 'bank';
    case EWallet = 'e_wallet';
    case LocalMethod = 'local_method';
}
