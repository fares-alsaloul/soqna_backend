<?php

namespace Modules\Settings\Services;

/**
 * What GET/PATCH /admin/settings may show and change (D-155). Every key has its validation rules, applied to
 * the value alone (keys contain dots). A key absent here, or with editable false, cannot be changed from the panel.
 *
 * - Read-only: decided rules shown for reference (D-94 last click), settings of a later phase or an absent
 *   feature (online gateway D-87, assistant P28), and content managed by its own screen (support, D-137).
 * - Values are stored as JSON in store_settings; null means "not set" where the rules allow it.
 */
final class SettingsRegistry
{
    /** @var array<string, array{group: string, editable: bool, rules?: array<string, list<mixed>>, reason?: string}> */
    public const DEFINITIONS = [
        'promotions.banner_interval_seconds' => ['group' => 'promotions', 'editable' => true, 'rules' => ['value' => ['required', 'integer', 'min:2', 'max:30']]],
        'referrals.validity_days' => ['group' => 'referrals', 'editable' => true, 'rules' => ['value' => ['required', 'integer', 'min:1', 'max:365']]],
        'referrals.multi_reseller_policy' => ['group' => 'referrals', 'editable' => false, 'reason' => 'D-06, D-94: last qualifying click, per product'],
        'referrals.click_dedup_minutes' => ['group' => 'referrals', 'editable' => true, 'rules' => ['value' => ['required', 'integer', 'min:1', 'max:1440']]],
        'referrals.click_rate_limit_per_minute' => ['group' => 'referrals', 'editable' => true, 'rules' => ['value' => ['required', 'integer', 'min:1', 'max:10000']]],
        'referrals.code_attempts_per_hour' => ['group' => 'referrals', 'editable' => true, 'rules' => ['value' => ['required', 'integer', 'min:1', 'max:1000']]],
        'referrals.crawler_user_agents' => ['group' => 'referrals', 'editable' => true, 'rules' => [
            'value' => ['required', 'array', 'min:1', 'max:100'], 'value.*' => ['required', 'string', 'min:2', 'max:100', 'distinct'],
        ]],
        'commissions.return_period_days' => ['group' => 'commissions', 'editable' => true, 'rules' => ['value' => ['required', 'integer', 'min:0', 'max:90']]],
        'resellers.reapply_after_days' => ['group' => 'resellers', 'editable' => true, 'rules' => ['value' => ['required', 'integer', 'min:0', 'max:365']]],
        'payments.online_timeout_minutes' => ['group' => 'payments', 'editable' => false, 'reason' => 'D-87: no online gateway in the first release'],
        'payments.transfer_submission_minutes' => ['group' => 'payments', 'editable' => true, 'rules' => ['value' => ['required', 'integer', 'min:10', 'max:10080']]],
        'payments.transfer_review_minutes' => ['group' => 'payments', 'editable' => true, 'rules' => ['value' => ['present', 'nullable', 'integer', 'min:10', 'max:10080']]],
        'payments.transfer_resubmission' => ['group' => 'payments', 'editable' => true, 'rules' => [
            'value' => ['required', 'array:max_attempts'], 'value.max_attempts' => ['present', 'nullable', 'integer', 'min:1', 'max:10'],
        ]],
        'inventory.transfer_reservation_minutes' => ['group' => 'inventory', 'editable' => true, 'rules' => ['value' => ['present', 'nullable', 'integer', 'min:10', 'max:10080']]],
        'orders.cod_max_amount' => ['group' => 'orders', 'editable' => true, 'rules' => [
            'value' => ['present', 'nullable', 'array'], 'value.*' => ['required', 'numeric', 'gt:0', 'max:9999999999999999'],
        ]],
        'orders.cod_confirmation_enabled' => ['group' => 'orders', 'editable' => true, 'rules' => ['value' => ['present', 'boolean']]],
        'payouts.rules' => ['group' => 'payouts', 'editable' => false, 'reason' => 'D-120: payout minimums and fees are managed as payout fee rules'],
        'payouts.four_eyes' => ['group' => 'payouts', 'editable' => true, 'rules' => ['value' => ['present', 'boolean']]],
        'support.whatsapp' => ['group' => 'support', 'editable' => false, 'reason' => 'D-137: edited with PUT /admin/support'],
        'support.faq' => ['group' => 'support', 'editable' => false, 'reason' => 'D-137: edited with PUT /admin/support'],
        'support.pages' => ['group' => 'support', 'editable' => false, 'reason' => 'D-137: edited with PUT /admin/support'],
        'files.private_retention_days' => ['group' => 'files', 'editable' => true, 'rules' => ['value' => ['present', 'nullable', 'integer', 'min:30', 'max:3650']]],
        'special_requests.max_open_per_user' => ['group' => 'special_requests', 'editable' => true, 'rules' => ['value' => ['required', 'integer', 'min:1', 'max:50']]],
        'special_requests.offer_response_days' => ['group' => 'special_requests', 'editable' => true, 'rules' => ['value' => ['required', 'integer', 'min:1', 'max:30']]],
        'assistant.daily_limit_per_user' => ['group' => 'assistant', 'editable' => false, 'reason' => 'P28: the assistant is not in the first release (D-72)'],
        'reels.max_duration_seconds' => ['group' => 'reels', 'editable' => true, 'rules' => ['value' => ['required', 'integer', 'min:5', 'max:600']]],
        'reels.max_size_mb' => ['group' => 'reels', 'editable' => true, 'rules' => ['value' => ['required', 'integer', 'min:1', 'max:500']]],
        'reels.view_dedup_minutes' => ['group' => 'reels', 'editable' => true, 'rules' => ['value' => ['required', 'integer', 'min:0', 'max:1440']]],
        'app.min_version_android' => ['group' => 'app', 'editable' => true, 'rules' => ['value' => ['present', 'nullable', 'string', 'regex:/^\d{1,4}\.\d{1,4}\.\d{1,4}$/']]],
        'app.min_version_ios' => ['group' => 'app', 'editable' => true, 'rules' => ['value' => ['present', 'nullable', 'string', 'regex:/^\d{1,4}\.\d{1,4}\.\d{1,4}$/']]],
        'app.maintenance' => ['group' => 'app', 'editable' => true, 'rules' => [
            'value' => ['required', 'array:enabled,message'], 'value.enabled' => ['required', 'boolean'],
            'value.message' => ['present', 'nullable', 'array:ar,en'], 'value.message.ar' => ['required_with:value.message', 'string', 'max:500'],
            'value.message.en' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]],
    ];

    /** @return array{group: string, editable: bool, rules?: array<string, list<mixed>>, reason?: string}|null */
    public static function get(string $key): ?array
    {
        return self::DEFINITIONS[$key] ?? null;
    }
}
