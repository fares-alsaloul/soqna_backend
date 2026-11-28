<?php

namespace Modules\Settings\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Currency\Models\Currency;
use Modules\Settings\Models\StoreSetting;

/**
 * System settings from the panel (P20, D-155). Every change is validated per key (SettingsRegistry) and audited
 * with the values before and after. Secrets never appear: they stay in .env and only "configured" flags are shown.
 */
class SettingsService
{
    public function __construct(
        private readonly StoreSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $rows = StoreSetting::query()->toBase()->orderBy('setting_key')->get(['setting_key', 'value', 'description', 'updated_at']);
        $out = [];
        foreach ($rows as $row) {
            $definition = SettingsRegistry::get((string) $row->setting_key);
            $out[] = [
                'key' => $row->setting_key,
                'group' => $definition['group'] ?? strstr((string) $row->setting_key, '.', true),
                'value' => is_string($row->value) ? json_decode($row->value, true) : null,
                'editable' => (bool) ($definition['editable'] ?? false),
                'read_only_reason' => ($definition['editable'] ?? false) ? null : ($definition['reason'] ?? 'Not editable from the panel'),
                'description' => $row->description,
                'updated_at' => $row->updated_at === null ? null : Carbon::parse((string) $row->updated_at)->toIso8601String(),
            ];
        }

        return $out;
    }

    /**
     * Decided rules shown for reference only; they are not settings and cannot change here.
     *
     * @return array<string, mixed>
     */
    public function policies(): array
    {
        $credentials = (string) config('souqna.push.fcm_credentials_path');

        return [
            'commission' => [
                'types' => ['fixed', 'percentage'],
                'per_product' => true,
                'fixed_is_per_unit' => true,
                'percentage_base' => 'product price minus discount; delivery and taxes excluded',
                'managed_by' => 'administration only',
                'decisions' => ['D-03', 'D-89', 'D-90', 'D-24'],
            ],
            'attribution' => [
                'model' => 'last_qualifying_click',
                'scope' => 'per_product',
                'validity_days' => $this->settings->int('referrals.validity_days'),
                'decisions' => ['D-06', 'D-93', 'D-94', 'D-156'],
            ],
            'taxes' => ['enabled' => false, 'decisions' => ['D-32']],
            'payments' => ['methods' => ['cod', 'wallet_transfer'], 'online_gateway' => null, 'decisions' => ['D-87']],
            'push' => [
                'driver' => (string) config('souqna.push.driver'),
                'configured' => $credentials !== '' && is_file($credentials),
                'decisions' => ['D-126'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $changes  key => new value
     * @return list<string> the keys that changed
     */
    public function update(array $changes, User $staff): array
    {
        $errors = [];
        foreach ($changes as $key => $value) {
            $definition = SettingsRegistry::get((string) $key);
            if ($definition === null || ! StoreSetting::query()->where('setting_key', $key)->exists()) {
                $errors["settings.{$key}"] = [__('settings.unknown_key')];

                continue;
            }
            if (! $definition['editable']) {
                $errors["settings.{$key}"] = [__('settings.read_only')];

                continue;
            }
            $validator = Validator::make(['value' => $value], $definition['rules'] ?? []);
            if ($validator->fails()) {
                $errors["settings.{$key}"] = $validator->errors()->all();

                continue;
            }
            if ($key === 'orders.cod_max_amount' && is_array($value)) {
                $active = Currency::query()->where('is_active', true)->pluck('code')->all();
                foreach (array_keys($value) as $code) {
                    if (! in_array($code, $active, true)) {
                        $errors["settings.{$key}"] = [__('settings.currency_inactive', ['currency' => (string) $code])];
                    }
                }
            }
        }
        if ($errors !== []) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: $errors);
        }

        return DB::transaction(function () use ($changes, $staff): array {
            $before = [];
            $after = [];
            foreach ($changes as $key => $value) {
                $row = StoreSetting::query()->where('setting_key', $key)->lockForUpdate()->firstOrFail();
                $old = $this->settings->raw((string) $key);
                if ($old === $value) {
                    continue;
                }
                $row->forceFill(['value' => $value, 'updated_by' => $staff->id])->save();
                $before[$key] = $old;
                $after[$key] = $value;
            }
            if ($after !== []) {
                $this->audit->record('settings.updated', null, before: $before, after: $after, actor: $staff);
            }

            return array_keys($after);
        });
    }
}
