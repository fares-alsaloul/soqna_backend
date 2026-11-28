<?php

namespace Modules\Referrals\Enums;

/** Allowed values of product_commission_rules.commission_type (CHECK constraint in the migration). */
enum ProductCommissionRuleCommissionType: string
{
    case Fixed = 'fixed';
    case Percentage = 'percentage';
}
