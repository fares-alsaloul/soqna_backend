<?php

namespace Modules\Payouts\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Auth\Enums\OtpCodePurpose;
use Modules\Auth\Services\OtpService;
use Modules\Payouts\Enums\ResellerPayoutAccountMethodType as Method;
use Modules\Payouts\Models\ResellerPayoutAccount;
use Modules\Resellers\Models\ResellerProfile;

/**
 * The marketer's payout accounts (D-25): bank, e-wallet or a local method approved by the store.
 *
 * - Every addition or change needs a fresh OTP on the marketer's phone and is audited (without the details).
 * - Details are encrypted at application level (encrypted cast) and only shown masked to the marketer.
 * - Accounts are immutable once used: a change of details creates a new account and deactivates the old one,
 *   so a change never alters an earlier payout request (D-25).
 * - At most one active default account (database guard).
 */
class PayoutAccountService
{
    public function __construct(private readonly OtpService $otp, private readonly AuditLogger $audit) {}

    public function requestOtp(User $user, string $locale): void
    {
        $this->otp->issue((string) $user->phone, OtpCodePurpose::PayoutAccountChange, $locale);
    }

    /** @param  array<string, string>  $details */
    public function add(ResellerProfile $profile, User $user, Method $method, string $name, array $details, bool $default, string $code): ResellerPayoutAccount
    {
        $this->otp->verify((string) $user->phone, OtpCodePurpose::PayoutAccountChange, $code);

        $account = DB::transaction(function () use ($profile, $method, $name, $details, $default): ResellerPayoutAccount {
            $first = ! ResellerPayoutAccount::query()->where('reseller_profile_id', $profile->id)->where('is_active', true)->exists();
            if ($default || $first) {
                $this->clearDefault($profile);
            }
            $account = new ResellerPayoutAccount;
            $account->forceFill([
                'reseller_profile_id' => $profile->id,
                'method_type' => $method,
                'method_name' => $name,
                'account_details_encrypted' => $details,
                'is_default' => $default || $first,
                'is_active' => true,
                'otp_verified_at' => now(),
            ])->save();

            return $account;
        });

        $this->audit->record('payout_accounts.added', $account, after: ['method_type' => $method->value, 'method_name' => $name, 'is_default' => $account->is_default], actor: $user);

        return $account;
    }

    /**
     * @param  array{method_name?: string, details?: array<string, string>, is_default?: bool, is_active?: bool}  $changes
     */
    public function change(ResellerPayoutAccount $account, User $user, array $changes, string $code): ResellerPayoutAccount
    {
        if (! $account->is_active) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'payouts.account_inactive');
        }
        $this->otp->verify((string) $user->phone, OtpCodePurpose::PayoutAccountChange, $code);

        $result = DB::transaction(function () use ($account, $changes): ResellerPayoutAccount {
            $account = ResellerPayoutAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $profile = ResellerProfile::query()->findOrFail($account->reseller_profile_id);

            if (($changes['is_active'] ?? true) === false) {
                $account->forceFill(['is_active' => false, 'is_default' => false])->save();

                return $account;
            }

            if (isset($changes['details']) || isset($changes['method_name'])) {
                // New details = a new account; the old one stays for the requests that used it.
                $wasDefault = $account->is_default;
                $account->forceFill(['is_active' => false, 'is_default' => false])->save();
                $copy = new ResellerPayoutAccount;
                $copy->forceFill([
                    'reseller_profile_id' => $account->reseller_profile_id,
                    'method_type' => $account->method_type,
                    'method_name' => $changes['method_name'] ?? $account->method_name,
                    'account_details_encrypted' => $changes['details'] ?? $account->account_details_encrypted,
                    'is_default' => false,
                    'is_active' => true,
                    'otp_verified_at' => now(),
                ])->save();
                $account = $copy;
                if ($wasDefault && ! isset($changes['is_default'])) {
                    $changes['is_default'] = true;
                }
            }

            if (($changes['is_default'] ?? false) === true) {
                $this->clearDefault($profile);
                $account->forceFill(['is_default' => true])->save();
            }
            $account->forceFill(['otp_verified_at' => now()])->save();

            return $account;
        });

        $this->audit->record('payout_accounts.changed', $result, before: ['account' => $account->id],
            after: ['account' => $result->id, 'is_active' => $result->is_active, 'is_default' => $result->is_default, 'details_changed' => isset($changes['details'])], actor: $user);

        return $result;
    }

    /** @return array<string, mixed> masked for the marketer: never the full number */
    public static function present(ResellerPayoutAccount $account): array
    {
        $details = (array) $account->account_details_encrypted;
        $number = (string) ($details['account_number'] ?? '');

        return [
            'id' => $account->id,
            'method_type' => $account->method_type->value,
            'method_name' => $account->method_name,
            'account_name' => $details['account_name'] ?? null,
            'account_number_masked' => $number === '' ? null : str_repeat('•', max(0, mb_strlen($number) - 4)).mb_substr($number, -4),
            'is_default' => $account->is_default,
            'is_active' => $account->is_active,
            'verified_at' => $account->otp_verified_at->toIso8601String(),
        ];
    }

    private function clearDefault(ResellerProfile $profile): void
    {
        ResellerPayoutAccount::query()->where('reseller_profile_id', $profile->id)->where('is_default', true)->update(['is_default' => false]);
    }
}
