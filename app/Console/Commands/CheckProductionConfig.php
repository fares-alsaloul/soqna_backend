<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * S-04 (P27): checks the loaded configuration against the production rules. Changes nothing and never prints a
 * secret value, only whether it is set. Run on the server after `php artisan optimize` and before going live:
 *
 *     php artisan souqna:check-production
 *
 * "Error" lines must be fixed. "Warning" lines are recommendations (for example Redis instead of the database).
 * Exit code 1 when any error is found, so a deploy script can stop on it.
 */
class CheckProductionConfig extends Command
{
    protected $signature = 'souqna:check-production';

    protected $description = 'Check that the configuration is safe for production (changes nothing, prints no secrets)';

    /** @return list<array{0: 'error'|'warning', 1: string}> */
    public function problems(): array
    {
        $problems = [];
        $error = function (bool $ok, string $message) use (&$problems): void {
            if (! $ok) {
                $problems[] = ['error', $message];
            }
        };
        $warning = function (bool $ok, string $message) use (&$problems): void {
            if (! $ok) {
                $problems[] = ['warning', $message];
            }
        };
        $https = fn (?string $url): bool => is_string($url) && str_starts_with($url, 'https://');
        $local = fn (string $value): bool => (bool) preg_match('/localhost|127\.0\.0\.1|\[::1\]/i', $value);

        $error(config('app.env') === 'production', 'APP_ENV must be "production".');
        $error(config('app.debug') === false, 'APP_DEBUG must be false.');
        $error(filled(config('app.key')), 'APP_KEY is empty: run "php artisan key:generate" once on this server.');
        $error($https(config('app.url')), 'APP_URL must start with https://.');

        $error(config('session.secure') === true, 'SESSION_SECURE_COOKIE must be true.');
        $error(config('session.encrypt') === true, 'SESSION_ENCRYPT must be true.');
        // Only config() is read: env() returns nothing once "php artisan optimize" has cached the configuration.
        $origins = array_values(array_filter((array) config('cors.allowed_origins')));
        $error($origins !== [] && collect($origins)->every($https), 'FRONTEND_URL (the admin panel) must be set and start with https://.');
        $stateful = implode(',', array_filter((array) config('sanctum.stateful')));
        $error($stateful !== '' && ! $local($stateful), 'SANCTUM_STATEFUL_DOMAINS must list only the admin panel domain, without localhost.');

        $level = strtolower((string) config('logging.channels.app.level', 'debug'));
        $error($level !== 'debug', 'LOG_LEVEL must not be "debug" (use "warning" or "error").');

        $error(config('souqna.otp.driver') !== 'log', 'OTP_DRIVER must not be "log": codes would be written to a file instead of sent by SMS.');
        $error(blank(config('souqna.otp.fixed_code')), 'OTP_FIXED_CODE must be empty.');
        $error(blank(config('souqna.admin_seed.phone')) && blank(config('souqna.admin_seed.password')),
            'ADMIN_SEED_PHONE and ADMIN_SEED_PASSWORD must be empty once the first admin exists.');

        $error((int) config('souqna.rate_limits.api_per_minute') <= 120, 'RATE_LIMIT_API_PER_MINUTE looks like a test value (more than 120).');
        $error((int) config('souqna.rate_limits.auth_per_minute') <= 20, 'RATE_LIMIT_AUTH_PER_MINUTE looks like a test value (more than 20).');
        $warning((int) config('souqna.auth.token_idle_days') > 0, 'APP_TOKEN_IDLE_DAYS is 0: app sign-in tokens never expire.');

        $share = (string) config('souqna.referrals.share_base_url');
        $error($https($share) && ! $local($share), 'REFERRAL_SHARE_BASE_URL (or APP_URL) must be the public https:// domain: share links use it.');

        $warning(config('souqna.push.driver') === 'fcm', 'PUSH_DRIVER is not "fcm": no push notifications will be sent.');
        $warning(config('souqna.push.driver') !== 'fcm' || is_file((string) config('souqna.push.fcm_credentials_path')),
            'FCM_CREDENTIALS_PATH does not point to a readable file.');
        $warning(config('cache.default') === 'redis', 'CACHE_STORE is not "redis" (recommended for production).');
        $warning(config('queue.default') === 'redis', 'QUEUE_CONNECTION is not "redis" (recommended for production).');
        $warning(config('mail.default') !== 'log', 'MAIL_MAILER is "log": no e-mail will be sent.');

        return $problems;
    }

    public function handle(): int
    {
        $problems = $this->problems();
        $errors = 0;

        foreach ($problems as [$kind, $message]) {
            if ($kind === 'error') {
                $errors++;
                $this->components->error($message);
            } else {
                $this->components->warn($message);
            }
        }

        if ($problems === []) {
            $this->components->info('The configuration passes every production check.');
        } elseif ($errors === 0) {
            $this->components->info('No errors. Review the warnings above.');
        }

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
