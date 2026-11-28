<?php

return [
    'methods' => [
        'cod' => 'Cash on delivery',
        'wallet_transfer' => 'Wallet transfer',
    ],
    'method_not_available' => 'This payment method is not available right now.',
    'not_cod' => 'This order is not paid by cash on delivery.',
    'already_paid' => 'This payment is already complete.',
    'collection_requires_shipped' => 'Collection can be recorded only for a shipped order awaiting payment.',
    'collected_amount_mismatch' => 'The collected amount must equal the order total (:total).',
    'collected_at_future' => 'The collection time cannot be in the future.',
    'not_wallet_transfer' => 'This order is not paid by wallet transfer.',
    'transfer_under_review' => 'A transfer for this order is already under review.',
    'transfer_not_pending' => 'This transfer is no longer awaiting review.',
    'rejection_reason_required' => 'A clear reason is required to reject a transfer.',
    'resubmission_not_allowed' => 'No more transfer submissions are allowed for this order (limit :max).',
    'receiving_wallet_inactive' => 'This wallet is not available for the order currency.',
    'order_not_awaiting_payment' => 'This order is not awaiting payment.',
    'submission_window_closed' => 'The time to submit the transfer for this order has ended.',
    'received_amount_short' => 'The full order total (:total) has not arrived. Reject the transfer with a reason instead.',
    'nothing_to_refund' => 'Nothing is left to refund on this payment.',
    'refund_not_pending' => 'This refund is already completed.',
    'refund_above_refundable' => 'The refund cannot exceed what is still refundable (:max).',
    'logo_invalid' => 'The file is not a valid image.',
    'logo_too_small' => 'The logo is too small: at least :min pixels.',
    'wallet_in_use' => 'A wallet that received transfers cannot be deleted, because their records point to it. Deactivate it instead.',
];
