<?php

return [
    'cart_empty' => 'The cart is empty.',
    'quantity_range' => 'The quantity must be between 0 and :max.',
    'total_mismatch' => 'The order total has changed. Review the new total and confirm.',
    'cod_limit_exceeded' => 'The order is above the cash on delivery limit.',
    'idempotency_key_required' => 'The Idempotency-Key header is required (16 to 100 characters).',
    'not_cancellable' => 'This order can no longer be cancelled.',
    'transition_not_allowed' => 'The order cannot move from :from to :to.',
    'customer_confirmation_required' => 'Record the confirmation with the customer before preparing the order.',
    'track_not_found' => 'No order matches this number and phone.',
    'guest_phone_staff' => 'This number belongs to an admin panel account and cannot be used to buy. Use another number for the order.',
];
