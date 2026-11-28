<?php

namespace Modules\Promotions\Enums;

/** Where a tap on the ad goes (D-162). */
enum PromoLinkType: string
{
    case None = 'none';
    case Product = 'product';
    case Category = 'category';
    case Path = 'path';
    case Url = 'url';
}
