<?php

namespace Modules\Promotions\Enums;

/** How often the same device may see the ad again (D-162). Enforced by the app and the store. */
enum PromoFrequency: string
{
    case Once = 'once';
    case Daily = 'daily';
    case EveryNDays = 'every_n_days';
}
