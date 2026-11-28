<?php

namespace Modules\Reviews\Enums;

/** Allowed values of product_reviews.status (CHECK constraint in the migration). */
enum ProductReviewStatus: string
{
    case Visible = 'visible';
    case Hidden = 'hidden';
}
