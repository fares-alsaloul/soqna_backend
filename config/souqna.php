<?php

/*
| Souqna application settings that are technical, not business rules.
| Business values (return period, commissions, payout rules, …) live in the
| store_settings table (P07) and are managed by the admin, not here.
*/
return [
    // Development System Admin (Modules/Auth/database/seeders/SystemAdminSeeder.php).
    // Leave empty outside local development; the seeder then skips.
    'admin_seed' => [
        'phone' => env('ADMIN_SEED_PHONE', ''),
        'password' => env('ADMIN_SEED_PASSWORD', ''),
    ],

    'auth' => [
        // App sign-in tokens expire after this many days without use (S-03). 0 turns the expiry off.
        'token_idle_days' => (int) env('APP_TOKEN_IDLE_DAYS', 60),
    ],

    'rate_limits' => [
        // Requests per minute for any /api endpoint (per user, or per IP for guests).
        'api_per_minute' => (int) env('RATE_LIMIT_API_PER_MINUTE', 60),

        // Requests per minute for /api/v1/admin endpoints, per staff member (S-07). Separate from the app limit.
        'admin_per_minute' => (int) env('RATE_LIMIT_ADMIN_PER_MINUTE', 300),

        // Requests per minute for auth endpoints, applied per IP and per phone.
        'auth_per_minute' => (int) env('RATE_LIMIT_AUTH_PER_MINUTE', 10),
    ],

    /*
    | OTP for registration and password reset (D-36, D-62). Channel: SMS.
    | Code, expiry and attempts approved in principle (P05 review). Resend and abuse limits are
    | provisional values, pending the owner's final approval.
    */
    /*
    | Push notifications (P18, D-127). "fake" keeps pushes in memory and calls no network; it stays the default
    | until a Firebase project exists. "fcm" uses FCM HTTP v1 with a service-account file kept outside Git.
    */
    'push' => [
        'driver' => env('PUSH_DRIVER', 'fake'),
        'fcm_credentials_path' => env('FCM_CREDENTIALS_PATH', ''),
    ],

    'otp' => [
        // Sender: "log" writes the code to storage/logs/otp-dev.log. Development only; refused in production.
        'driver' => env('OTP_DRIVER', 'log'),

        // Fixed code for development and testing (e.g. 123456). Empty = random code.
        // Ignored in production: the code is always random there.
        'fixed_code' => env('OTP_FIXED_CODE', ''),

        'length' => 6,
        'ttl_minutes' => 5,
        'max_attempts' => 5,

        // Seconds to wait before each resend: 1st resend 60 s, 2nd 120 s, then 300 s.
        'resend_cooldowns' => [60, 120, 300],
        'max_per_hour' => (int) env('OTP_MAX_PER_HOUR', 5),
        'max_per_day' => (int) env('OTP_MAX_PER_DAY', 10),

        // After this many wrong codes for a phone within the window, sending is blocked for block_hours.
        'failed_limit' => 15,
        'failed_window_hours' => 24,
        'block_hours' => 24,

        // Country codes allowed at launch (+967 only): the main protection against SMS pumping.
        'allowed_prefixes' => ['+967'],
    ],

    // Sign-in lockout per phone number (customers and staff).
    'login' => [
        'max_attempts' => (int) env('LOGIN_MAX_ATTEMPTS', 5),
        'lockout_minutes' => (int) env('LOGIN_LOCKOUT_MINUTES', 15),
    ],

    // Public base URL of shared referral links: {base}/p/{product-slug}?r={short-code} (docs/architecture/06-links.md).
    // The official domain is chosen at launch (D-47); the landing page itself is P12b.
    'referrals' => [
        // An empty REFERRAL_SHARE_BASE_URL falls back to APP_URL.
        'share_base_url' => rtrim((string) (env('REFERRAL_SHARE_BASE_URL') ?: env('APP_URL', 'http://localhost')), '/'),
    ],

    /*
    | Mobile app identifiers for store buttons and App Links / Universal Links (P12b). Values come from the release
    | (the app id is still Flutter's placeholder com.example.souqna); empty = the feature stays hidden.
    */
    'app' => [
        'android_package' => (string) env('APP_ANDROID_PACKAGE', ''),
        // Comma-separated SHA-256 certificate fingerprints (AA:BB:…), for assetlinks.json.
        'android_sha256_fingerprints' => array_values(array_filter(array_map('trim', explode(',', (string) env('APP_ANDROID_SHA256_FINGERPRINTS', ''))))),
        'ios_team_id' => (string) env('APP_IOS_TEAM_ID', ''),
        'ios_bundle_id' => (string) env('APP_IOS_BUNDLE_ID', ''),
        'app_store_url' => (string) env('APP_STORE_URL', ''),
    ],

    // Public stock status (P10): "limited" at or below this many available units (approved 2026-11-22).
    'inventory' => [
        'limited_threshold' => (int) env('INVENTORY_LIMITED_THRESHOLD', 5),
    ],

    /*
    | Product images (P09). Files go through the Storage facade, so the disk can move to object
    | storage later (D-47) by changing CATALOG_IMAGES_DISK only.
    */
    // D-166: guest carts unchanged this long are deleted daily (carts:prune-guests); the web cart cookie lives as long.
    'cart' => [
        'guest_retention_days' => (int) env('CART_GUEST_RETENTION_DAYS', 90),
    ],

    'catalog' => [
        // D-164: prices are entered in YER only. Any other currency is the YER price × the YER→currency
        // exchange rate in force, rounded half-up to this many decimals (0 = whole units, owner, 2026-11-27).
        'converted_price_decimals' => 0,
        'images' => [
            'disk' => env('CATALOG_IMAGES_DISK', 'public'),
            'max_per_product' => 10,
            'max_kilobytes' => 5120,
            'min_dimension' => 300,
            'max_dimension' => 6000,
            // Generated on the queue. "og" is the small Open Graph image for link previews (D-11, P12b).
            'variants' => [
                'thumb' => ['width' => 300, 'height' => 300, 'fit' => 'cover', 'quality' => 80],
                'medium' => ['width' => 800, 'height' => 800, 'fit' => 'contain', 'quality' => 82],
                'og' => ['width' => 1200, 'height' => 630, 'fit' => 'cover', 'quality' => 75],
            ],
        ],
    ],

    // Reels (P09b). Local storage is NOT production-ready until the video provider is chosen (D-143).
    'reels' => [
        'disk' => env('REELS_DISK', 'public'),
        'thumbnail_max_kilobytes' => 2048,
    ],

    // CSV report exports (D-154): status and file kept this long for the requester.
    'reports' => [
        'export_ttl_hours' => (int) env('REPORT_EXPORT_TTL_HOURS', 24),
    ],
];
