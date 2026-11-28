<?php

namespace Modules\Catalog\Enums;

/** Allowed values of products.status (CHECK constraint in the migrations). */
enum ProductStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Inactive = 'inactive';
    case Archived = 'archived';
}
