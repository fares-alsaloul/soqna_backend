<?php

namespace Modules\Inventory\Enums;

/** Allowed values of stock_reservations.status (CHECK constraint in the migration). */
enum StockReservationStatus: string
{
    case Active = 'active';
    case Released = 'released';
    case Consumed = 'consumed';
}
