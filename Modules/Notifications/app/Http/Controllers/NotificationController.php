<?php

namespace Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Notifications\Http\Resources\NotificationPresenter;
use Modules\Notifications\Models\UserNotification;

/** The signed-in user's own notifications (customers, marketers and staff). Another user's notification is 404. */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'unread' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
        ]);
        $user = $this->user($request);

        $page = UserNotification::query()->where('user_id', $user->id)
            ->when(($data['unread'] ?? false) == true, fn ($q) => $q->whereNull('read_at'))
            ->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 20));
        $locale = $this->locale($request, $user);
        $page->setCollection($page->getCollection()->map(fn (UserNotification $n) => NotificationPresenter::present($n, $locale)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return ApiResponse::success(['unread' => UserNotification::query()->where('user_id', $this->user($request)->id)->whereNull('read_at')->count()]);
    }

    public function markRead(Request $request, int $notificationId): JsonResponse
    {
        $user = $this->user($request);
        $notification = UserNotification::query()->where('user_id', $user->id)->findOrFail($notificationId);
        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return ApiResponse::success(NotificationPresenter::present($notification, $this->locale($request, $user)));
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $count = UserNotification::query()->where('user_id', $this->user($request)->id)->whereNull('read_at')->update(['read_at' => now()]);

        return ApiResponse::success(['marked' => $count]);
    }

    /** The request language set by the locale middleware, as for every other endpoint; ar or en only (D-88). */
    private function locale(Request $request, User $user): string
    {
        $locale = app()->getLocale();

        return in_array($locale, ['ar', 'en'], true) ? $locale : (in_array($user->preferred_locale, ['ar', 'en'], true) ? $user->preferred_locale : 'ar');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
