<?php

namespace Modules\Inventory\Enums;

/** Allowed values of stock_movements.movement_type (CHECK constraint in the migration). */
enum StockMovementMovementType: string
{
    case StockIn = 'stock_in';
    case AdjustmentIn = 'adjustment_in';
    case AdjustmentOut = 'adjustment_out';
    case Reservation = 'reservation';
    case ReservationRelease = 'reservation_release';
    case ShipmentDeduction = 'shipment_deduction';
    case RefusedReturn = 'refused_return';
    case ReturnRestock = 'return_restock';
}
