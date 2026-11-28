<?php

namespace Modules\Payouts\Enums;

/** Allowed values of payout_fee_rules.fee_type (CHECK constraint in the migration). */
enum PayoutFeeRuleFeeType: string
{
    case Fixed = 'fixed';
    case Percentage = 'percentage';
}
