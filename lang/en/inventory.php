<?php

return [
    'insufficient_stock' => 'The requested quantity is not available.',
    'reservation_consumed' => 'The shipment for this reservation has left, so it cannot be released.',
    'reservation_released' => 'This reservation was released, so it cannot be deducted.',
    'quantity_positive' => 'The quantity must be greater than zero.',
    'delta_zero' => 'The adjustment cannot be zero.',
    'reason_required' => 'A reason is required for an adjustment.',
    'warehouse_in_use' => 'A warehouse with stock or movements cannot be deleted. Deactivate it instead.',
    'idempotency_key_required' => 'The Idempotency-Key header is required (16 to 100 characters).',
];
