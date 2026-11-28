<?php

namespace Modules\Referrals\Enums;

/** Allowed values of referral_clicks.event_type (CHECK constraint in the migration). */
enum ReferralClickEventType: string
{
    case LinkClick = 'link_click';
    case ManualCode = 'manual_code';
    case InstallReferrer = 'install_referrer';
}
