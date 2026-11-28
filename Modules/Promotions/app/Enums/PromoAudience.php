<?php

namespace Modules\Promotions\Enums;

/** Who sees the ad: everyone, visitors without an account, or signed-in users (D-162). */
enum PromoAudience: string
{
    case All = 'all';
    case Guests = 'guests';
    case SignedIn = 'signed_in';
}
