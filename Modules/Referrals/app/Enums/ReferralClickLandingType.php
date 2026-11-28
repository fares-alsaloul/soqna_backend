<?php

namespace Modules\Referrals\Enums;

/** Allowed values of referral_clicks.landing_type (CHECK constraint in the migration). */
enum ReferralClickLandingType: string
{
    case Product = 'product';
    case Reel = 'reel';
}
