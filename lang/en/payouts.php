<?php

return [
    'account_inactive' => 'This payout account is no longer active.',
    'amount_decimals' => 'The amount must have at most :decimals decimal places.',
    'percentage_range' => 'The percentage must be between 0 and 100 with at most two decimals.',
    'same_currency' => 'The two currencies must differ.',
    'start_in_past' => 'The start time cannot be in the past.',
    'rule_start_taken' => 'A rule already starts at this time.',
    'no_wallet' => 'You have no commission wallet in this currency.',
    'method_not_configured' => 'This payout method is not available for this currency yet.',
    'conversion_not_configured' => 'Payouts between these currencies are not available yet.',
    'below_minimum' => 'The amount is below the minimum payout (:min).',
    'net_not_positive' => 'Nothing would be left after fees.',
    'reason_required' => 'A reason is required.',
    'not_approvable' => 'This payout is not awaiting review.',
    'not_cancellable' => 'This payout can no longer be cancelled.',
    'not_payable' => 'Only an approved payout can be marked paid or failed.',
    'four_eyes' => 'The person who approved this payout cannot confirm its payment.',
];
