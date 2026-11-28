<?php

namespace Modules\Shipping\Enums;

/** Allowed values of shipments.status (CHECK constraint in the migration). */
enum ShipmentStatus: string
{
    case Pending = 'pending';
    case Preparing = 'preparing';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';
    case Refused = 'refused';
    case ReturnedToWarehouse = 'returned_to_warehouse';
    case Cancelled = 'cancelled';
}
