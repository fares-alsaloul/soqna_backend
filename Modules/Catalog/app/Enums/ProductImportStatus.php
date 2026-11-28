<?php

namespace Modules\Catalog\Enums;

/** Allowed values of product_imports.status (CHECK constraint in the migration). */
enum ProductImportStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';
}
