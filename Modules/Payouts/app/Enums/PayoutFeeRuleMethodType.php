<?php

namespace Modules\Payouts\Enums;

/** Allowed values of payout_fee_rules.method_type (CHECK constraint in the migration). */
enum PayoutFeeRuleMethodType: string
{
    case Bank = 'bank';
    case EWallet = 'e_wallet';
    case LocalMethod = 'local_method';
}
