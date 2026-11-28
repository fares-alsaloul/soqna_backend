<?php

namespace Modules\Payouts\Enums;

/** Allowed values of currency_conversion_fee_rules.fee_type (CHECK constraint in the migration). */
enum CurrencyConversionFeeRuleFeeType: string
{
    case Fixed = 'fixed';
    case Percentage = 'percentage';
}
