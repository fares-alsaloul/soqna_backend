<?php

namespace Modules\Promotions\Enums;

/** Where an ad shows (D-168): the popup on opening (D-162), or a slide of the home page banner slider. */
enum PromoPlacement: string
{
    case Popup = 'popup';
    case Banner = 'banner';
}
