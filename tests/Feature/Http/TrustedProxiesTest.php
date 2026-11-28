<?php

namespace Tests\Feature\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** The client IP behind the web store (approved 2026-11-27): forwarded headers only from listed proxies. */
class TrustedProxiesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::get('/_test/client-ip', fn (Request $request) => response()->json(['ip' => $request->ip()]));
    }

    private function ipFor(?string $forwardedFor): string
    {
        $headers = $forwardedFor === null ? [] : ['X-Forwarded-For' => $forwardedFor];

        return $this->getJson('/_test/client-ip', $headers)->assertOk()->json('ip');
    }

    public function test_forwarded_header_is_ignored_when_no_proxy_is_trusted(): void
    {
        config(['trustedproxy.proxies' => null]);

        $this->assertSame('127.0.0.1', $this->ipFor('203.0.113.9'));
    }

    public function test_a_trusted_proxy_passes_the_shopper_ip(): void
    {
        config(['trustedproxy.proxies' => ['127.0.0.1']]);

        $this->assertSame('203.0.113.9', $this->ipFor('203.0.113.9'));
    }

    public function test_addresses_a_shopper_adds_before_the_proxy_are_ignored(): void
    {
        config(['trustedproxy.proxies' => ['127.0.0.1']]);

        // The shopper sent "6.6.6.6"; the proxy appended the real address.
        $this->assertSame('203.0.113.9', $this->ipFor('6.6.6.6, 203.0.113.9'));
    }

    public function test_another_caller_cannot_choose_its_ip(): void
    {
        config(['trustedproxy.proxies' => ['10.0.0.5']]);

        $this->assertSame('127.0.0.1', $this->ipFor('203.0.113.9'));
    }

    public function test_the_config_refuses_trust_all(): void
    {
        foreach (['*', '**', ' * , ** '] as $value) {
            putenv("TRUSTED_PROXIES={$value}");
            $_ENV['TRUSTED_PROXIES'] = $_SERVER['TRUSTED_PROXIES'] = $value;
            $this->assertNull((require base_path('config/trustedproxy.php'))['proxies'], $value);
        }

        putenv('TRUSTED_PROXIES=10.0.0.5, 10.1.0.0/16');
        $_ENV['TRUSTED_PROXIES'] = $_SERVER['TRUSTED_PROXIES'] = '10.0.0.5, 10.1.0.0/16';
        $this->assertSame(['10.0.0.5', '10.1.0.0/16'], (require base_path('config/trustedproxy.php'))['proxies']);

        putenv('TRUSTED_PROXIES');
        unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
    }

    public function test_the_sign_in_limit_counts_each_shopper_apart(): void
    {
        config(['trustedproxy.proxies' => ['127.0.0.1'], 'souqna.rate_limits.auth_per_minute' => 3]);

        $attempt = fn (string $ip, int $n) => $this->postJson('/api/v1/auth/login', [
            'phone' => '+96777'.str_pad((string) $n, 7, '0', STR_PAD_LEFT),
            'password' => 'wrong-password',
        ], ['X-Forwarded-For' => $ip]);

        foreach ([1, 2, 3] as $n) {
            $this->assertNotSame(429, $attempt('203.0.113.9', $n)->status());
        }
        $attempt('203.0.113.9', 4)->assertStatus(429);

        // Another shopper behind the same store server is not blocked.
        $this->assertNotSame(429, $attempt('198.51.100.7', 5)->status());
    }
}
