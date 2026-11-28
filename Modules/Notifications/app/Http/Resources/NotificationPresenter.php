<?php

namespace Modules\Notifications\Http\Resources;

use Illuminate\Support\Facades\Lang;
use Modules\Notifications\Models\UserNotification;

/** Renders a stored notification in the reader's language (D-88): title and body from lang/{ar,en}/notifications.php. */
class NotificationPresenter
{
    /** @return array<string, mixed> */
    public static function present(UserNotification $notification, string $locale): array
    {
        $data = (array) $notification->data;
        $params = self::params((array) ($data['params'] ?? []), $locale);

        return [
            'id' => $notification->id,
            'type' => $notification->type,
            'title' => self::text("notifications.{$notification->type}.title", $params, $locale),
            'body' => self::text("notifications.{$notification->type}.body", $params, $locale),
            'link' => $data['link'] ?? null,
            'read_at' => $notification->read_at?->toIso8601String(),
            'created_at' => $notification->created_at->toIso8601String(),
        ];
    }

    /**
     * Plain text (no markup) for a push: the same strings.
     *
     * @return array{title: string, body: string}
     */
    public static function texts(UserNotification $notification, string $locale): array
    {
        $p = self::present($notification, $locale);

        return ['title' => $p['title'], 'body' => $p['body']];
    }

    /**
     * Status values are translated too (e.g. "shipped" → "تم الشحن").
     *
     * @param  array<string, mixed>  $params
     * @return array<string, string>
     */
    private static function params(array $params, string $locale): array
    {
        $out = [];
        foreach ($params as $key => $value) {
            $value = (string) $value;
            $out[$key] = $key === 'status' && Lang::has("notifications.statuses.{$value}", $locale) ? __("notifications.statuses.{$value}", [], $locale) : $value;
        }

        return $out;
    }

    /** @param  array<string, string>  $params */
    private static function text(string $key, array $params, string $locale): string
    {
        return Lang::has($key, $locale) ? (string) __($key, $params, $locale) : (string) __($key, $params, 'ar');
    }
}
