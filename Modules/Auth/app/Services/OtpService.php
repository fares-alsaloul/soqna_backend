<?php

namespace Modules\Auth\Services;

use App\Support\Api\ApiException;
use App\Support\PhoneNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Modules\Auth\Contracts\OtpSender;
use Modules\Auth\Enums\OtpCodePurpose;
use Modules\Auth\Models\OtpCode;

/**
 * Issues and verifies one-time codes (D-36, D-62; flow studied in docs/integrations/otp-providers.md §5).
 *
 * - One active code per (phone, purpose): a new request expires the previous code.
 * - Codes are stored as an HMAC only, compared in constant time, and accepted once.
 * - Limits come from config('souqna.otp'). The fixed development code is ignored in production.
 */
class OtpService
{
    public function __construct(private readonly OtpSender $sender) {}

    public function issue(string $phone, OtpCodePurpose $purpose, string $locale): void
    {
        $this->assertAllowedCountry($phone);
        $this->assertNotBlocked($phone, $purpose);
        $this->assertWithinSendLimits($phone, $purpose);

        $code = $this->newCode();

        DB::transaction(function () use ($phone, $purpose, $code): void {
            // Only one active code: expire any earlier unused code for the same phone and purpose.
            OtpCode::query()
                ->where('phone', $phone)
                ->where('purpose', $purpose->value)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->update(['expires_at' => now()]);

            $otp = new OtpCode;
            $otp->forceFill([
                'phone' => $phone,
                'purpose' => $purpose,
                'code_hash' => $this->hash($phone, $purpose, $code),
                'attempts' => 0,
                'expires_at' => now()->addMinutes((int) config('souqna.otp.ttl_minutes')),
            ])->save();
        });

        $this->sender->send($phone, $code, $purpose, $locale);
    }

    /**
     * Accepts the code once. Throws OTP_EXPIRED, OTP_INVALID or OTP_ATTEMPTS_EXCEEDED otherwise.
     */
    public function verify(string $phone, OtpCodePurpose $purpose, string $code): void
    {
        $maxAttempts = (int) config('souqna.otp.max_attempts');

        // The attempt counter must be committed even when the code is wrong, so the
        // outcome is decided inside the transaction and the error is thrown after it.
        $outcome = DB::transaction(function () use ($phone, $purpose, $code, $maxAttempts): string {
            /** @var OtpCode|null $otp */
            $otp = OtpCode::query()
                ->where('phone', $phone)
                ->where('purpose', $purpose->value)
                ->whereNull('consumed_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($otp === null || $otp->expires_at->isPast()) {
                return 'expired';
            }

            if ($otp->attempts >= $maxAttempts) {
                return 'exceeded';
            }

            if (! hash_equals($otp->code_hash, $this->hash($phone, $purpose, $code))) {
                $otp->forceFill(['attempts' => $otp->attempts + 1])->save();

                return $otp->attempts >= $maxAttempts ? 'exceeded' : 'invalid';
            }

            $otp->forceFill(['consumed_at' => now()])->save();

            return 'ok';
        });

        match ($outcome) {
            'ok' => null,
            'expired' => throw new ApiException('OTP_EXPIRED', 422, 'auth.otp_expired'),
            'invalid' => throw new ApiException('OTP_INVALID', 422, 'auth.otp_invalid'),
            'exceeded' => throw new ApiException('OTP_ATTEMPTS_EXCEEDED', 429, 'auth.otp_attempts_exceeded'),
        };
    }

    /** Fixed development code when configured outside production, otherwise a CSPRNG code. */
    public function newCode(): string
    {
        $length = (int) config('souqna.otp.length');
        $fixed = (string) config('souqna.otp.fixed_code');

        if ($fixed !== '') {
            if (app()->isProduction()) {
                Log::channel('security')->critical('OTP_FIXED_CODE is set in production and was ignored; using random codes.');
            } elseif (preg_match('/^\d{'.$length.'}$/', $fixed) === 1) {
                return $fixed;
            } else {
                Log::channel('security')->warning("OTP_FIXED_CODE must be {$length} digits; using random codes.");
            }
        }

        return str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
    }

    private function hash(string $phone, OtpCodePurpose $purpose, string $code): string
    {
        // Bound to the phone and purpose, keyed with the app key: a leaked hash is useless elsewhere.
        return hash_hmac('sha256', $phone.'|'.$purpose->value.'|'.$code, (string) config('app.key'));
    }

    private function assertAllowedCountry(string $phone): void
    {
        foreach ((array) config('souqna.otp.allowed_prefixes') as $prefix) {
            if (str_starts_with($phone, (string) $prefix)) {
                return;
            }
        }

        throw ValidationException::withMessages(['phone' => __('auth.phone_country_not_supported')]);
    }

    private function assertNotBlocked(string $phone, OtpCodePurpose $purpose): void
    {
        $window = now()->subHours((int) config('souqna.otp.failed_window_hours'));

        $failed = (int) OtpCode::query()
            ->where('phone', $phone)
            ->where('purpose', $purpose->value)
            ->where('created_at', '>=', $window)
            ->sum('attempts');

        if ($failed >= (int) config('souqna.otp.failed_limit')) {
            Log::channel('security')->warning('OTP sending blocked after repeated wrong codes', ['phone' => PhoneNumber::mask($phone), 'purpose' => $purpose->value]);

            throw $this->tooMany((int) config('souqna.otp.block_hours') * 3600);
        }
    }

    private function assertWithinSendLimits(string $phone, OtpCodePurpose $purpose): void
    {
        $recent = OtpCode::query()
            ->where('phone', $phone)
            ->where('purpose', $purpose->value)
            ->where('created_at', '>=', now()->subDay())
            ->orderByDesc('id')
            ->pluck('created_at');

        $lastHour = $recent->filter(fn (Carbon $at) => $at->greaterThanOrEqualTo(now()->subHour()))->count();

        if ($recent->count() >= (int) config('souqna.otp.max_per_day') || $lastHour >= (int) config('souqna.otp.max_per_hour')) {
            throw $this->tooMany(3600);
        }

        if ($recent->isNotEmpty()) {
            // The n-th resend waits cooldowns[n-1]; later resends keep the last (longest) value.
            $cooldowns = array_values((array) config('souqna.otp.resend_cooldowns'));
            $index = max(0, min($lastHour, count($cooldowns)) - 1);
            $readyAt = $recent->first()->copy()->addSeconds((int) $cooldowns[$index]);

            if ($readyAt->isFuture()) {
                throw $this->tooMany((int) ceil(now()->diffInSeconds($readyAt, true)));
            }
        }
    }

    private function tooMany(int $retryAfterSeconds): ApiException
    {
        return new ApiException('TOO_MANY_REQUESTS', 429, 'errors.too_many_requests', retryAfter: $retryAfterSeconds);
    }
}
