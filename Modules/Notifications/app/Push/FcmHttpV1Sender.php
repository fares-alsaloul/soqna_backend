<?php

namespace Modules\Notifications\Push;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Firebase Cloud Messaging HTTP v1 (D-127), with no extra package: a service-account JWT (RS256, signed with
 * openssl) is exchanged for an OAuth access token, cached until shortly before it expires, then each message is
 * posted to projects/{project}/messages:send.
 *
 * The service-account file lives outside Git; only its path is in .env (FCM_CREDENTIALS_PATH). Tokens are never
 * logged in full.
 */
class FcmHttpV1Sender implements PushSender
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** @var array{project_id: string, client_email: string, private_key: string, token_uri: string}|null */
    private ?array $credentials = null;

    public function __construct(private readonly string $credentialsPath) {}

    public function send(string $token, string $title, string $body, array $data): bool
    {
        $credentials = $this->credentials();

        try {
            $response = Http::withToken($this->accessToken())->acceptJson()->timeout(10)
                ->post("https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send", [
                    'message' => [
                        'token' => $token,
                        'notification' => ['title' => $title, 'body' => $body],
                        'data' => array_map('strval', $data),
                        'android' => ['priority' => 'high'],
                        'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
                    ],
                ]);
        } catch (ConnectionException $e) {
            throw new PushTemporaryFailure('FCM unreachable', 0, $e);
        }

        if ($response->successful()) {
            return true;
        }
        $code = (string) data_get($response->json(), 'error.details.0.errorCode', data_get($response->json(), 'error.status', ''));
        // The token is gone or malformed: delete it, do not retry.
        if ($response->status() === 404 || in_array($code, ['UNREGISTERED', 'INVALID_ARGUMENT', 'SENDER_ID_MISMATCH'], true)) {
            return false;
        }
        if ($response->status() === 401) {
            Cache::forget($this->cacheKey()); // stale access token: get a new one on retry
        }

        throw new PushTemporaryFailure("FCM HTTP {$response->status()} {$code}");
    }

    private function accessToken(): string
    {
        return (string) Cache::remember($this->cacheKey(), now()->addMinutes(50), function (): string {
            $c = $this->credentials();
            $now = time();
            $segments = [
                $this->b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)),
                $this->b64(json_encode(['iss' => $c['client_email'], 'scope' => self::SCOPE, 'aud' => $c['token_uri'], 'iat' => $now, 'exp' => $now + 3600], JSON_THROW_ON_ERROR)),
            ];
            $signature = '';
            if (! openssl_sign(implode('.', $segments), $signature, $c['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Could not sign the FCM service-account JWT.');
            }
            $segments[] = $this->b64($signature);

            try {
                $response = Http::asForm()->timeout(10)->post($c['token_uri'], [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => implode('.', $segments),
                ]);
            } catch (ConnectionException $e) {
                throw new PushTemporaryFailure('OAuth endpoint unreachable', 0, $e);
            }
            if (! $response->successful() || ! is_string($response->json('access_token'))) {
                throw new PushTemporaryFailure("OAuth HTTP {$response->status()}");
            }

            return $response->json('access_token');
        });
    }

    /** @return array{project_id: string, client_email: string, private_key: string, token_uri: string} */
    private function credentials(): array
    {
        if ($this->credentials !== null) {
            return $this->credentials;
        }
        if ($this->credentialsPath === '' || ! is_readable($this->credentialsPath)) {
            throw new RuntimeException('FCM service-account file not readable (FCM_CREDENTIALS_PATH).');
        }
        $json = json_decode((string) file_get_contents($this->credentialsPath), true);
        if (! is_array($json) || ! isset($json['project_id'], $json['client_email'], $json['private_key'])) {
            throw new RuntimeException('FCM service-account file is incomplete.');
        }

        return $this->credentials = [
            'project_id' => (string) $json['project_id'],
            'client_email' => (string) $json['client_email'],
            'private_key' => (string) $json['private_key'],
            'token_uri' => (string) ($json['token_uri'] ?? 'https://oauth2.googleapis.com/token'),
        ];
    }

    private function cacheKey(): string
    {
        return 'fcm:access-token:'.sha1($this->credentialsPath);
    }

    private function b64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
