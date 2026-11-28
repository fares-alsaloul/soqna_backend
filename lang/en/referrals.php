<?php

return [
    'base_amount_invalid' => 'The YER base amount must be a whole number greater than zero.',
    'one_type_only' => 'A product has one commission type: fixed or percentage, not both.',
    'manual_currency_invalid' => 'A manual amount must be for an active currency other than YER.',
    'amount_invalid' => 'The amount must be greater than zero with at most :decimals decimal places.',
    'rate_invalid' => 'The rate must be between 0.01 and 100 with at most two decimals.',
    'period_invalid' => 'Invalid display period: the end must be after the start and in the future.',
    'currency_not_covered' => 'No manual amount and no exchange rate in force for: :currencies (D-60).',
    'rule_superseded' => 'This is an old version of the rule. Change the current version.',
    'rule_already_active' => 'The rule is already active.',
    'rule_already_paused' => 'The rule is already paused.',
    'reseller_not_eligible' => 'This is for approved marketers who are not suspended.',
    'commission_rule_invalid_type' => 'A product has one commission type: fixed or percentage, not both.',
    'commission_rule_missing_amount' => 'A fixed commission needs a manual amount or an exchange rate in force for every active currency.',
    'commission_not_active' => 'This product has no commission in force, so no link can be created.',
    'link_disabled_by_admin' => 'The administration disabled this link, so you cannot enable it.',
    'link_already_active' => 'The link is already active.',
    'link_already_disabled' => 'The link is already disabled.',
    'share_text' => ':name for :price on Souqna. Order it here: :url — or enter the code :code in the app.',
    'estimate_note' => 'An estimate only: the final commission depends on payment, delivery and the return period.',
];
