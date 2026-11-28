<?php

namespace Tests\Feature\Notifications;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Notifications\Jobs\SendPushNotification;
use Modules\Notifications\Models\UserNotification;
use Modules\Notifications\Push\FakePushSender;
use Modules\Notifications\Push\FcmHttpV1Sender;
use Modules\Notifications\Push\PushSender;
use Modules\Notifications\Push\PushTemporaryFailure;
use Modules\Notifications\Services\Notifier;
use Modules\Users\Models\DeviceToken;
use Tests\Feature\Auth\AuthTestCase;

/** P18 batch 2: push channel (D-127). FCM itself is untested without a Firebase project: its client is tested against fake HTTP. */
class PushTest extends AuthTestCase
{
    private FakePushSender $push;

    protected function setUp(): void
    {
        parent::setUp();
        $this->push = new FakePushSender;
        $this->app->instance(PushSender::class, $this->push);
    }

    public function test_a_push_goes_to_every_device_in_the_users_language(): void
    {
        $user = $this->customer(['preferred_locale' => 'en']);
        DeviceToken::factory()->create(['user_id' => $user->id, 'token' => 'token-android-aaaaaaaaaaaa', 'platform' => 'android']);
        DeviceToken::factory()->create(['user_id' => $user->id, 'token' => 'token-ios-bbbbbbbbbbbbbbbb', 'platform' => 'ios']);

        $n = app(Notifier::class)->notify($user, 'test', ['name' => 'Sara'], ['screen' => 'order', 'id' => 'ABC'], 'event:push:1');

        $this->assertCount(2, $this->push->sent);
        $this->assertSame(['Test notice', 'Hello Sara.'], [$this->push->sent[0]['title'], $this->push->sent[0]['body']]);
        $this->assertEquals(['screen' => 'order', 'id' => 'ABC', 'notification_id' => (string) $n?->id, 'type' => 'test'], $this->push->sent[0]['data']);
        $this->assertNotNull(DeviceToken::query()->where('token', 'token-ios-bbbbbbbbbbbbbbbb')->value('last_used_at'));

        // In-app only: no push.
        app(Notifier::class)->notify($user, 'test', ['name' => 'Sara'], null, 'event:push:2', push: false);
        $this->assertCount(2, $this->push->sent);
    }

    public function test_an_invalid_token_is_deleted(): void
    {
        $user = $this->customer();
        DeviceToken::factory()->create(['user_id' => $user->id, 'token' => 'gone-token-cccccccccccc']);
        DeviceToken::factory()->create(['user_id' => $user->id, 'token' => 'live-token-dddddddddddd']);
        $this->push->invalid = ['gone-token-cccccccccccc'];

        app(Notifier::class)->notify($user, 'test', ['name' => 'x'], null, 'event:push:invalid');

        $this->assertSame(['live-token-dddddddddddd'], DeviceToken::query()->pluck('token')->all());
        $this->assertCount(1, $this->push->sent);
        $this->assertSame('gone-t…cccc', SendPushNotification::mask('gone-token-cccccccccccc')); // never logged in full
    }

    public function test_a_push_failure_never_fails_the_operation_and_a_retry_skips_devices_already_reached(): void
    {
        $user = $this->customer();
        DeviceToken::factory()->create(['user_id' => $user->id, 'token' => 'first-token-eeeeeeeeeeee']);
        DeviceToken::factory()->create(['user_id' => $user->id, 'token' => 'second-token-ffffffffffff']);
        $this->push->failTimes = 1; // the first device fails once

        $n = app(Notifier::class)->notify($user, 'test', ['name' => 'x'], null, 'event:push:retry');
        $this->assertNotNull($n, 'the notification is stored even when the push fails');
        $this->assertSame(1, UserNotification::query()->count());
        $this->assertCount(1, $this->push->sent); // only the second device on the first attempt

        // The queue retries: the second device is not sent twice.
        (new SendPushNotification($n->id))->handle($this->push);
        $this->assertSame(['second-token-ffffffffffff', 'first-token-eeeeeeeeeeee'], array_column($this->push->sent, 'token'));
        $this->assertSame([10, 60, 300, 900], (new SendPushNotification($n->id))->backoff);

        $this->push->failTimes = 10;
        $this->expectException(PushTemporaryFailure::class);
        Cache::flush();
        (new SendPushNotification($n->id))->handle($this->push); // a failing attempt throws, so the queue retries
    }

    public function test_fcm_http_v1_client_against_fake_endpoints(): void
    {
        // Generating a key needs an OpenSSL config; on Windows PHP builds it is not found by default, so use the one
        // shipped with PHP when OPENSSL_CONF is not set. (Signing with an existing key, as production does, needs none.)
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $shipped = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        if (getenv('OPENSSL_CONF') === false && is_file($shipped)) {
            $options['config'] = $shipped;
        }
        $key = openssl_pkey_new($options);
        $this->assertNotFalse($key);
        openssl_pkey_export($key, $pem, null, $options);
        $path = storage_path('framework/testing-fcm-'.uniqid().'.json');
        file_put_contents($path, json_encode(['project_id' => 'souqna-test', 'client_email' => 'push@souqna-test.iam.gserviceaccount.com', 'private_key' => $pem, 'token_uri' => 'https://oauth2.googleapis.com/token']));

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::sequence()
                ->push(['name' => 'projects/souqna-test/messages/1'])
                ->push(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404)
                ->push(['error' => ['status' => 'UNAVAILABLE']], 503),
        ]);

        try {
            $sender = new FcmHttpV1Sender($path);
            $this->assertTrue($sender->send('device-token-1', 'عنوان', 'نص', ['screen' => 'order']));
            $this->assertFalse($sender->send('device-token-2', 't', 'b', []));
            try {
                $sender->send('device-token-3', 't', 'b', []);
                $this->fail('503 accepted');
            } catch (PushTemporaryFailure) {
                $this->addToAssertionCount(1);
            }

            Http::assertSentCount(4); // one OAuth exchange (cached) + three messages
            Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth2') && str_starts_with((string) $r['assertion'], 'eyJ') && substr_count((string) $r['assertion'], '.') === 2);
            Http::assertSent(fn (Request $r) => $r->url() === 'https://fcm.googleapis.com/v1/projects/souqna-test/messages:send'
                && $r->hasHeader('Authorization', 'Bearer ya29.test')
                && $r['message']['token'] === 'device-token-1' && $r['message']['notification']['title'] === 'عنوان' && $r['message']['data'] === ['screen' => 'order']);
        } finally {
            @unlink($path);
        }
    }

    public function test_the_fake_sender_is_the_default(): void
    {
        $this->app->forgetInstance(PushSender::class);
        config(['souqna.push.driver' => 'fake']);
        $this->assertInstanceOf(FakePushSender::class, app(PushSender::class));
        $this->app->forgetInstance(PushSender::class);
        config(['souqna.push.driver' => 'fcm', 'souqna.push.fcm_credentials_path' => '/nowhere.json']);
        $this->assertInstanceOf(FcmHttpV1Sender::class, app(PushSender::class));
    }
}
