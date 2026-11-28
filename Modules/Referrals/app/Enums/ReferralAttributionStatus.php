<?php

namespace Modules\Referrals\Enums;

/** Allowed values of referral_attributions.status (CHECK constraint in the migration). */
enum ReferralAttributionStatus: string
{
    case Active = 'active';
    case Replaced = 'replaced';
    case Expired = 'expired';
}
