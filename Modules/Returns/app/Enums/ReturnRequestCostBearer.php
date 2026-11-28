<?php

namespace Modules\Returns\Enums;

/** Allowed values of returns.cost_bearer (CHECK constraint in the migration). */
enum ReturnRequestCostBearer: string
{
    case Store = 'store';
    case Customer = 'customer';
}
