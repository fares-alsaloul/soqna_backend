<?php

namespace Modules\Notifications\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\Notifications\Http\Resources\NotificationPresenter;
use Modules\Notifications\Models\UserNotification;
use Modules\Notifications\Push\PushSender;
use Modules\Notifications\Push\PushTemporaryFailure;
use Modules\Users\Models\DeviceToken;

/**
 * Sends one stored notification as a push to each of the recipient's devices, in the recipient's preferred
 * language (D-88). Queued, after commit (Notifier).
 *
 * - Temporary failures are retried with backoff; a device already reached is never sent twice (per-token mark).
 * - A token the provider reports as invalid is deleted.
 * - Tokens are logged masked only.
 */
class SendPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /** @var list<int> seconds between attempts */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public readonly int $notificationId) {}

    public function handle(PushSender $sender): void
    {
        $notification = UserNotification::query()->find($this->notificationId);
        $user = $notification === null ? null : User::query()->find($notification->user_id);
        if ($notification === null || $user === null) {
            return;
        }
        $locale = in_array($user->preferred_locale, ['ar', 'en'], true) ? $user->preferred_locale : 'ar';
        $texts = NotificationPresenter::texts($notification, $locale);
        $data = array_map('strval', array_filter((array) (($notification->data['link'] ?? null) ?: []), 'is_scalar'));
        $data['notification_id'] = (string) $notification->id;
        $data['type'] = $notification->type;

        $failed = null;
        foreach (DeviceToken::query()->where('user_id', $user->id)->get() as $device) {
            $mark = "push:{$notification->id}:{$device->id}";
            if (Cache::has($mark)) {
                continue; // reached on an earlier attempt
            }
            try {
                if ($sender->send($device->token, $texts['title'], $texts['body'], $data)) {
                    Cache::put($mark, true, now()->addDay());
                    $device->forceFill(['last_used_at' => now()])->save();
                } else {
                    Log::channel('push')->info('Invalid device token removed.', ['token' => self::mask($device->token), 'user_id' => $user->id]);
                    $device->delete();
                }
            } catch (PushTemporaryFailure $e) {
                Log::channel('push')->warning('Push failed, will retry.', ['token' => self::mask($device->token), 'notification_id' => $notification->id, 'error' => $e->getMessage()]);
                $failed = $e;
            }
        }

        if ($failed !== null) {
            throw $failed; // the queue retries with backoff; reached devices are skipped
        }
    }

    public static function mask(string $token): string
    {
        return mb_substr($token, 0, 6).'…'.mb_substr($token, -4);
    }
}
