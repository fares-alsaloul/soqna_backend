<?php

namespace Modules\Notifications\Services;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Notifications\Jobs\SendPushNotification;
use Modules\Notifications\Models\UserNotification;

/**
 * The single way to notify someone (P18).
 *
 * - Stores an in-app notification first: a translation key and its parameters (never a rendered text), so it is
 *   shown in the reader's language at read time (D-88), plus deep-link data for the target screen (06-links.md).
 * - Called by listeners of events that are dispatched after commit only, so a rolled-back operation notifies
 *   nobody. A repeated event writes nothing: dedupe_key = hash(event source + recipient) is unique (D-126).
 * - Then queues the push (when asked). A push failure never affects the original operation.
 * - Never put customer personal data in a marketer's notification (D-35, D-50): callers pass only what may be shown.
 */
class Notifier
{
    /**
     * @param  array<string, scalar|null>  $params  translation parameters
     * @param  array<string, scalar>|null  $link  deep-link data, e.g. ['screen' => 'order', 'id' => '01…']
     */
    public function notify(User|int $recipient, string $type, array $params, ?array $link, string $source, bool $push = true): ?UserNotification
    {
        $userId = $recipient instanceof User ? $recipient->id : $recipient;
        $notification = new UserNotification;
        $notification->forceFill([
            'user_id' => $userId,
            'type' => $type,
            'dedupe_key' => hash('sha256', $source.':'.$userId),
            'data' => ['params' => $params, 'link' => $link, 'push' => $push],
            'created_at' => now(),
        ]);

        try {
            $notification->save();
        } catch (UniqueConstraintViolationException) {
            return null; // already notified for this event (D-126)
        }

        if ($push) {
            $id = $notification->id;
            // Never for a rolled-back write. A push problem never fails the original operation (even on a sync queue).
            DB::afterCommit(function () use ($id): void {
                try {
                    SendPushNotification::dispatch($id);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        }

        return $notification;
    }

    /**
     * Staff holding a permission (directly through a role, or system admin) get the same in-app notice (D-128).
     *
     * @param  array<string, scalar|null>  $params
     * @param  array<string, scalar>|null  $link
     */
    public function notifyPermission(string $permission, string $type, array $params, ?array $link, string $source): int
    {
        $userIds = DB::table('users as u')
            ->join('user_roles as ru', 'ru.user_id', '=', 'u.id')
            ->join('roles as r', 'r.id', '=', 'ru.role_id')
            ->leftJoin('role_permissions as pr', 'pr.role_id', '=', 'r.id')
            ->leftJoin('permissions as p', 'p.id', '=', 'pr.permission_id')
            ->where('u.status', 'active')
            ->where(fn ($q) => $q->where('p.code', $permission)->orWhere('r.code', 'system_admin'))
            ->distinct()->pluck('u.id');

        $sent = 0;
        foreach ($userIds as $id) {
            if ($this->notify((int) $id, $type, $params, $link, $source, push: false) !== null) {
                $sent++;
            }
        }

        return $sent;
    }
}
