<?php

namespace Modules\Referrals\Enums;

/** Allowed values of referral_links.status (CHECK constraint in the migration). */
enum ReferralLinkStatus: string
{
    case Active = 'active';
    case Disabled = 'disabled';
}
