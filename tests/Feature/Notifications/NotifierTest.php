<?php

namespace Tests\Feature\Notifications;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Notifications\Jobs\SendPushNotification;
use Modules\Notifications\Models\UserNotification;
use Modules\Notifications\Services\Notifier;
use Tests\Feature\Auth\AuthTestCase;

/** P18 batch 1: stored notifications, dedupe, language, own data only, staff by permission (D-88, D-126, D-128). */
class NotifierTest extends AuthTestCase
{
    public function test_a_notification_is_stored_once_and_shown_in_the_readers_language(): void
    {
        Queue::fake();
        $user = $this->customer(['name' => 'سارة', 'preferred_locale' => 'ar']);
        $notifier = app(Notifier::class);

        $first = $notifier->notify($user, 'test', ['name' => 'سارة'], ['screen' => 'home'], 'event:1');
        $again = $notifier->notify($user, 'test', ['name' => 'سارة'], ['screen' => 'home'], 'event:1');
        $this->assertNotNull($first);
        $this->assertNull($again, 'D-126: a repeated event writes nothing');
        $this->assertSame(1, UserNotification::query()->count());
        Queue::assertPushed(SendPushNotification::class, 1);

        // Stored as key + parameters, rendered at read time.
        $this->assertEquals(['params' => ['name' => 'سارة'], 'link' => ['screen' => 'home'], 'push' => true], UserNotification::query()->firstOrFail()->data);
        $this->bearer($user)->getJson('/api/v1/notifications', ['Accept-Language' => 'ar'])->assertOk()
            ->assertJsonPath('data.0.title', 'إشعار تجريبي')->assertJsonPath('data.0.body', 'مرحباً سارة.')->assertJsonPath('data.0.link.screen', 'home');
        $this->bearer($user)->getJson('/api/v1/notifications', ['Accept-Language' => 'en'])
            ->assertJsonPath('data.0.title', 'Test notice')->assertJsonPath('data.0.body', 'Hello سارة.');
    }

    public function test_a_rolled_back_write_leaves_nothing(): void
    {
        Queue::fake();
        $user = $this->customer();

        DB::beginTransaction();
        app(Notifier::class)->notify($user, 'test', ['name' => 'x'], null, 'event:rollback');
        DB::rollBack();

        $this->assertSame(0, UserNotification::query()->count());
        Queue::assertNothingPushed(); // the push waits for the commit (afterCommit)
    }

    public function test_users_read_and_mark_only_their_own_notifications(): void
    {
        Queue::fake();
        $me = $this->customer();
        $other = $this->customer();
        $notifier = app(Notifier::class);
        $mine = [];
        foreach ([1, 2, 3] as $n) {
            $mine[] = $notifier->notify($me, 'test', ['name' => "n{$n}"], null, "event:me:{$n}")?->id;
        }
        $theirs = $notifier->notify($other, 'test', ['name' => 'x'], null, 'event:other')?->id;

        $this->bearer($me)->getJson('/api/v1/notifications')->assertJsonCount(3, 'data')->assertJsonPath('data.0.id', $mine[2]);
        $this->bearer($me)->getJson('/api/v1/notifications/unread-count')->assertJsonPath('data.unread', 3);
        $this->bearer($me)->postJson("/api/v1/notifications/{$theirs}/read")->assertNotFound();

        $this->bearer($me)->postJson("/api/v1/notifications/{$mine[0]}/read")->assertOk()->assertJsonPath('data.read_at', fn ($v) => $v !== null);
        $this->bearer($me)->getJson('/api/v1/notifications?unread=1')->assertJsonCount(2, 'data');
        $this->bearer($me)->postJson('/api/v1/notifications/read-all')->assertOk()->assertJsonPath('data.marked', 2);
        $this->bearer($me)->getJson('/api/v1/notifications/unread-count')->assertJsonPath('data.unread', 0);

        $this->bearer($other)->getJson('/api/v1/notifications/unread-count')->assertJsonPath('data.unread', 1);
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->getJson('/api/v1/notifications')->assertUnauthorized();
    }

    public function test_staff_notices_go_to_holders_of_the_permission_without_push(): void
    {
        Queue::fake();
        $finance = $this->userWithRoles(['finance_staff']);
        $admin = $this->userWithRoles(['system_admin']);
        $officer = $this->userWithRoles(['orders_officer']);
        $suspended = $this->userWithRoles(['finance_staff'], ['status' => 'suspended']);

        $sent = app(Notifier::class)->notifyPermission('payouts.view', 'test', ['name' => 'x'], null, 'payout:1:requested');

        $this->assertSame(2, $sent);
        $this->assertEqualsCanonicalizing([$finance->id, $admin->id], UserNotification::query()->pluck('user_id')->all());
        $this->assertSame(0, UserNotification::query()->whereIn('user_id', [$officer->id, $suspended->id])->count());
        Queue::assertNothingPushed(); // staff notices are in-app only (D-128)
        $this->assertSame(0, app(Notifier::class)->notifyPermission('payouts.view', 'test', ['name' => 'x'], null, 'payout:1:requested'));
    }
}
