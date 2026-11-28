<?php

namespace Modules\Users\Http\Controllers\Admin;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Auth\Services\PermissionService;

/**
 * Customers in the admin panel (P20 task 6, D-157): customers.view to read, customers.manage to suspend.
 * A customer is any account with the customer role and no staff role; staff are managed under /admin/staff.
 */
class CustomerController extends Controller
{
    private const RECENT = 10;

    public function __construct(private readonly AuditLogger $audit) {}

    /** GET /admin/customers: search by name or phone, filter by status, newest first. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', Rule::enum(UserStatus::class)],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $query = $this->customers()->withCount('orders')->orderByDesc('id');
        if (isset($filters['q'])) {
            $term = '%'.addcslashes($filters['q'], '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('name', 'like', $term)->orWhere('phone', 'like', $term));
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $page = $query->paginate((int) ($filters['per_page'] ?? 20));
        $page->getCollection()->transform(fn (User $u): array => $this->summary($u));

        return ApiResponse::success(JsonResource::collection($page));
    }

    /** GET /admin/customers/{customerId}: profile, totals per currency, recent orders, addresses and reviews. */
    public function show(string $customerId): JsonResponse
    {
        $user = $this->find($customerId);

        $totals = DB::table('orders')->where('user_id', $user->id)->where('status', '!=', 'cancelled')
            ->groupBy('currency')->orderBy('currency')
            ->get([DB::raw('currency'), DB::raw('COUNT(*) as orders'), DB::raw('SUM(grand_total) as total')])
            ->map(fn (object $r): array => ['currency' => $r->currency, 'orders' => (int) $r->orders, 'total' => (string) $r->total])->all();

        $orders = DB::table('orders')->where('user_id', $user->id)->orderByDesc('placed_at')->orderByDesc('id')->limit(self::RECENT)
            ->get(['public_id', 'status', 'payment_method', 'currency', 'grand_total', 'placed_at'])
            ->map(fn (object $o): array => [
                'id' => $o->public_id, 'status' => $o->status, 'payment_method' => $o->payment_method,
                'total' => ['amount' => (string) $o->grand_total, 'currency' => $o->currency], 'placed_at' => (string) $o->placed_at,
            ])->all();

        $addresses = DB::table('addresses')->leftJoin('delivery_zones as z', 'z.id', '=', 'addresses.delivery_zone_id')
            ->where('addresses.user_id', $user->id)->orderByDesc('addresses.is_default')->orderBy('addresses.id')
            ->get(['addresses.id', 'addresses.label', 'addresses.recipient_name', 'addresses.phone', 'addresses.address_line', 'addresses.landmark',
                'addresses.is_default', 'addresses.is_active', 'z.city', 'z.area'])
            ->map(fn (object $a): array => [
                'id' => (int) $a->id, 'label' => $a->label, 'recipient_name' => $a->recipient_name, 'phone' => $a->phone,
                'city' => $a->city, 'area' => $a->area, 'address_line' => $a->address_line, 'landmark' => $a->landmark,
                'is_default' => (bool) $a->is_default, 'is_active' => (bool) $a->is_active,
            ])->all();

        $reviews = DB::table('product_reviews as r')->join('products as p', 'p.id', '=', 'r.product_id')
            ->where('r.user_id', $user->id)->orderByDesc('r.id')->limit(self::RECENT)
            ->get(['r.id', 'r.rating', 'r.comment', 'r.status', 'r.created_at', 'p.public_id', 'p.slug'])
            ->map(fn (object $r): array => [
                'id' => (int) $r->id, 'rating' => (int) $r->rating, 'comment' => $r->comment, 'status' => $r->status,
                'product' => ['id' => $r->public_id, 'slug' => $r->slug], 'created_at' => (string) $r->created_at,
            ])->all();

        return ApiResponse::success(array_merge($this->summary($user), [
            'email' => $user->email,
            'preferred_locale' => $user->preferred_locale,
            'totals' => $totals, // per currency, never summed across currencies (D-M14)
            'recent_orders' => $orders,
            'addresses' => $addresses,
            'recent_reviews' => $reviews,
        ]));
    }

    /**
     * POST /admin/customers/{customerId}/suspend: {"suspended": bool, "reason"?: string}.
     * Suspending ends every session (all tokens) and blocks sign-in; reactivating allows it again. Audited.
     */
    public function suspend(Request $request, string $customerId): JsonResponse
    {
        $data = $request->validate([
            'suspended' => ['required', 'boolean'],
            'reason' => ['required_if:suspended,true', 'nullable', 'string', 'max:500'],
        ]);
        $user = $this->find($customerId);
        $to = $data['suspended'] ? UserStatus::Suspended : UserStatus::Active;

        if ($user->status !== $to) {
            $from = $user->status;
            DB::transaction(function () use ($user, $to): void {
                $user->forceFill(['status' => $to])->save();
                if ($to === UserStatus::Suspended) {
                    $user->tokens()->delete();
                }
            });
            /** @var User $staff */
            $staff = $request->user();
            $this->audit->record($to === UserStatus::Suspended ? 'customers.suspended' : 'customers.reactivated', $user,
                before: ['status' => $from->value], after: ['status' => $to->value], actor: $staff, meta: ['reason' => $data['reason'] ?? null]);
        }

        return ApiResponse::success($this->summary($user->loadCount('orders')));
    }

    /** @return Builder<User> */
    private function customers(): Builder
    {
        return User::query()->with('roles:id,code')
            ->whereHas('roles', fn (Builder $q) => $q->where('code', 'customer'))
            ->whereDoesntHave('roles', fn (Builder $q) => $q->whereNotIn('code', PermissionService::NON_STAFF_ROLES));
    }

    private function find(string $publicId): User
    {
        return $this->customers()->where('public_id', $publicId)->first() ?? throw ApiException::fromCode(ErrorCode::NotFound);
    }

    /** @return array<string, mixed> */
    private function summary(User $user): array
    {
        return [
            'id' => $user->public_id,
            'name' => $user->name,
            'phone' => $user->phone,
            'status' => $user->status->value,
            'preferred_currency' => $user->preferred_currency,
            'is_marketer' => $user->roles->contains('code', 'reseller'),
            'orders_count' => (int) ($user->orders_count ?? 0),
            'created_at' => $user->created_at->toIso8601String(),
        ];
    }
}
