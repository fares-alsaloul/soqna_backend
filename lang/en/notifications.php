<?php

// In-app and push texts (P18). Stored notifications keep the key and parameters; the text is rendered in the
// reader's language (D-88). Marketer notices never include customer data (D-35, D-50).
return [
    'test' => [
        'title' => 'Test notice',
        'body' => 'Hello :name.',
    ],
    'order_placed' => [
        'title' => 'Order received',
        'body' => 'We received your order :order (total :total).',
    ],
    'order_status' => [
        'title' => 'Order update',
        'body' => 'Your order :order is :status.',
    ],
    'order_delivered_paid' => [
        'title' => 'Order delivered',
        'body' => 'Your order :order was delivered and the payment recorded. Thank you!',
    ],
    'payment_confirmed' => [
        'title' => 'Payment confirmed',
        'body' => 'We confirmed your transfer of :total for order :order.',
    ],
    'transfer_rejected' => [
        'title' => 'Transfer not accepted',
        'body' => 'Your transfer for order :order was not accepted: :reason. You can submit it again.',
    ],
    'refund_completed' => [
        'title' => 'Refund sent',
        'body' => 'We refunded :amount for order :order.',
    ],
    'reseller_approved' => [
        'title' => 'You are now a marketer',
        'body' => 'Your application was approved. Share your product links and earn commissions.',
    ],
    'reseller_rejected' => [
        'title' => 'Application not approved',
        'body' => 'Your application was not approved: :reason',
    ],
    'reseller_changes_requested' => [
        'title' => 'Changes requested',
        'body' => 'Please update your application: :reason',
    ],
    'attributed_order' => [
        'title' => 'New order through your link',
        'body' => 'An order through your link: :product × :quantity.',
    ],
    'commission_approved' => [
        'title' => 'Commission approved',
        'body' => ':amount for :product, awaiting the return period.',
    ],
    'commission_available' => [
        'title' => 'Commission available',
        'body' => ':amount for :product is now available to withdraw.',
    ],
    'commission_cancelled' => [
        'title' => 'Commission cancelled',
        'body' => 'The commission for :product was cancelled.',
    ],
    'commission_reversed' => [
        'title' => 'Commission reversed',
        'body' => 'The commission for :product was reversed after a return.',
    ],
    'payout_approved' => [
        'title' => 'Payout approved',
        'body' => 'Your payout of :amount was approved and will be transferred.',
    ],
    'payout_rejected' => [
        'title' => 'Payout not approved',
        'body' => 'Your payout of :amount was not approved: :reason. The amount is available again.',
    ],
    'payout_paid' => [
        'title' => 'Payout sent',
        'body' => 'Your payout of :amount was transferred.',
    ],
    'payout_failed' => [
        'title' => 'Payout transfer failed',
        'body' => 'The transfer of :amount failed: :reason. The amount is available again.',
    ],
    'staff_application_submitted' => [
        'title' => 'New marketer application',
        'body' => 'A marketer application awaits review.',
    ],
    'staff_transfer_submitted' => [
        'title' => 'Transfer to verify',
        'body' => 'A wallet transfer of :amount awaits verification.',
    ],
    'staff_payout_requested' => [
        'title' => 'New payout request',
        'body' => 'A payout request of :amount awaits review.',
    ],
    'staff_commission_rate_missing' => [
        'title' => 'Exchange rate missing',
        'body' => 'An attributed order in :currency has no commission amount: add an exchange rate.',
    ],
    'special_request_offered' => [
        'title' => 'We found what you asked for',
        'body' => 'Offer for your special request: :price, available within :days days. Open the request to accept or decline.',
    ],
    'special_request_unavailable' => [
        'title' => 'We could not find your request',
        'body' => 'We could not source your special request: :note',
    ],
    'special_request_fulfilled' => [
        'title' => 'Your request is available',
        'body' => 'We added the product you asked for (:request). Open it and order it like any product.',
    ],
    'special_request_accepted' => [
        'title' => 'Special request offer accepted',
        'body' => 'The customer accepted the offer on special request :request. Add the product to the catalog and link it.',
    ],
    'special_request_declined' => [
        'title' => 'Special request offer declined',
        'body' => 'The customer declined the offer on special request :request.',
    ],
    'staff_order_placed' => [
        'title' => 'New order',
        'body' => 'New order :number for :amount.',
    ],
    'staff_order_cancelled' => [
        'title' => 'A customer cancelled an order',
        'body' => 'The customer cancelled order :number. Reason: :reason',
    ],
    'staff_delivery_refused' => [
        'title' => 'Delivery refused',
        'body' => 'The customer refused delivery of order :number.',
    ],
    'staff_stock_low' => [
        'title' => 'Stock running low',
        'body' => ':available left of “:product”.',
    ],
    'staff_stock_out' => [
        'title' => 'Out of stock',
        'body' => '“:product” is out of stock and hidden from customers until you add stock.',
    ],
    'staff_special_request' => [
        'title' => 'New special request',
        'body' => 'A customer is looking for a product we don\'t have. Open it to reply.',
    ],
    'staff_review_reported' => [
        'title' => 'Review reported',
        'body' => 'Someone reported a review that needs checking.',
    ],
    'statuses' => [
        'pending_payment' => 'awaiting payment',
        'confirmed' => 'confirmed',
        'preparing' => 'being prepared',
        'shipped' => 'on its way',
        'delivered' => 'delivered',
        'cancelled' => 'cancelled',
        'delivery_refused' => 'delivery refused',
    ],
];
