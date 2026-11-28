<?php

namespace Modules\Orders\Enums;

/** Allowed values of orders.status (CHECK constraint in the migration). */
enum OrderStatus: string
{
    case PendingPayment = 'pending_payment';
    case Confirmed = 'confirmed';
    case Preparing = 'preparing';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case DeliveryRefused = 'delivery_refused';
}
