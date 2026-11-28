<?php

namespace Modules\SpecialRequests\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Auth\Services\PermissionService;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Product;
use Modules\Currency\Models\Currency;
use Modules\Notifications\Services\Notifier;
use Modules\Settings\Services\StoreSettings;
use Modules\SpecialRequests\Enums\SpecialRequestOfferStatus as OfferStatus;
use Modules\SpecialRequests\Enums\SpecialRequestStatus as Status;
use Modules\SpecialRequests\Models\SpecialRequest;
use Modules\SpecialRequests\Models\SpecialRequestOffer;

/**
 * The team side of a special request (P19b, FR-116, FR-117, state machine §11), permission special_requests.manage.
 *
 * - Assign: to staff holding special_requests.manage; submitted moves to in_review. Reassigning an open request is allowed.
 * - Offer and "unavailable": by the assigned staff member only, from in_review. The customer is notified (in-app and push).
 * - The offer price is informational (D-142): buying is a normal order at the catalog price (BR-203).
 * - No stock, money, commission or attribution (BR-196, BR-205). Every transition is in the history and audited.
 */
class SpecialRequestAdminService
{
    public function __construct(
        private readonly SpecialRequestService $requests,
        private readonly PermissionService $permissions,
        private readonly StoreSettings $settings,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
    ) {}

    public function find(string $publicId): SpecialRequest
    {
        return SpecialRequest::query()->where('public_id', $publicId)->first()
            ?? throw new ApiException(ErrorCode::NotFound->value, 404, 'special_requests.not_found');
    }

    public function assign(SpecialRequest $request, User $assignee, User $actor): SpecialRequest
    {
        if (! $this->permissions->isStaff($assignee) || ! $this->permissions->has($assignee, 'special_requests.manage')) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'special_requests.assignee_not_allowed', errors: [
                'assignee_id' => [__('special_requests.assignee_not_allowed')],
            ]);
        }

        $result = DB::transaction(function () use ($request, $assignee, $actor): SpecialRequest {
            $locked = $this->lock($request);
            if (! in_array($locked->status, SpecialRequestService::OPEN, true)) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'special_requests.closed');
            }
            $before = ['assigned_to' => $locked->assigned_to, 'status' => $locked->status->value];
            $from = $locked->status;
            $to = $from === Status::Submitted ? Status::InReview : $from;
            $locked->forceFill(['assigned_to' => $assignee->id, 'status' => $to])->save();
            if ($to !== $from) {
                $this->requests->history($locked, $from, $to, $actor);
            }
            $this->audit->record('special_requests.assigned', $locked, before: $before, after: ['assigned_to' => $assignee->id, 'status' => $to->value], actor: $actor);

            return $locked;
        });

        return $result;
    }

    /** @param  array{price: numeric-string|float|int, currency?: string|null, availability_days: int, response_days?: int|null}  $data */
    public function offer(SpecialRequest $request, array $data, User $actor): SpecialRequest
    {
        return DB::transaction(function () use ($request, $data, $actor): SpecialRequest {
            $locked = $this->lockForAssignee($request, $actor);

            $currency = $data['currency'] ?? null;
            if ($currency === null || $currency === '') {
                $currency = (string) DB::table('users')->where('id', $locked->user_id)->value('preferred_currency');
            }
            $active = Currency::query()->where('code', $currency)->where('is_active', true)->first();
            if ($active === null) {
                throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'special_requests.currency_inactive', errors: [
                    'currency' => [__('special_requests.currency_inactive')],
                ]);
            }
            $price = round((float) $data['price'], $active->decimal_places);
            if ($price <= 0) {
                throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'special_requests.price_invalid', errors: [
                    'price' => [__('special_requests.price_invalid')],
                ]);
            }
            $days = $data['response_days'] ?? $this->settings->int('special_requests.offer_response_days') ?? 3;

            $offer = new SpecialRequestOffer;
            $offer->forceFill([
                'special_request_id' => $locked->id,
                'price' => $price,
                'currency' => $active->code,
                'availability_days' => $data['availability_days'],
                'response_deadline_at' => now()->addDays($days),
                'status' => OfferStatus::Sent,
                'created_by' => $actor->id,
            ])->save();

            $locked->forceFill(['status' => Status::Offered])->save();
            $this->requests->history($locked, Status::InReview, Status::Offered, $actor);
            $this->audit->record('special_requests.offered', $locked, after: [
                'offer_id' => $offer->id, 'price' => (string) $price, 'currency' => $active->code,
                'availability_days' => $data['availability_days'], 'response_deadline_at' => $offer->response_deadline_at->toIso8601String(),
            ], actor: $actor);

            $this->notifier->notify($locked->user_id, 'special_request_offered', [
                'price' => number_format($price, $active->decimal_places, '.', '').' '.$active->code,
                'days' => $data['availability_days'],
            ], self::link($locked), 'special_request_offered:'.$offer->id);

            return $locked;
        });
    }

    public function markUnavailable(SpecialRequest $request, string $note, User $actor): SpecialRequest
    {
        return DB::transaction(function () use ($request, $note, $actor): SpecialRequest {
            $locked = $this->lockForAssignee($request, $actor);
            $locked->forceFill(['status' => Status::Unavailable])->save();
            $this->requests->history($locked, Status::InReview, Status::Unavailable, $actor, $note);
            $this->audit->record('special_requests.unavailable', $locked, after: ['note' => $note], actor: $actor);

            $this->notifier->notify($locked->user_id, 'special_request_unavailable', ['note' => $note], self::link($locked), 'special_request_unavailable:'.$locked->id);

            return $locked;
        });
    }

    /**
     * Links an existing active catalog product to an accepted request (BR-203, D-141) and tells the customer.
     * The product was added through the usual catalog service (P09): its price is the one unified catalog price
     * (D-80), and buying it is a normal order. Nothing here touches stock, money or commission.
     */
    public function fulfil(SpecialRequest $request, string $productPublicId, User $actor): SpecialRequest
    {
        $product = Product::query()->where('public_id', $productPublicId)->first();
        if ($product === null || $product->status !== ProductStatus::Active) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'special_requests.product_not_active', errors: [
                'product_id' => [__('special_requests.product_not_active')],
            ]);
        }

        return DB::transaction(function () use ($request, $product, $actor): SpecialRequest {
            $locked = $this->lock($request);
            if ($locked->status !== Status::Accepted) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'special_requests.not_accepted');
            }
            $locked->forceFill(['status' => Status::Fulfilled, 'product_id' => $product->id])->save();
            $this->requests->history($locked, Status::Accepted, Status::Fulfilled, $actor);
            $this->audit->record('special_requests.fulfilled', $locked, after: ['product_id' => $product->id], actor: $actor);

            $this->notifier->notify($locked->user_id, 'special_request_fulfilled', ['request' => SpecialRequestService::ref($locked)],
                ['screen' => 'product', 'slug' => $product->slug], 'special_request_fulfilled:'.$locked->id);

            return $locked;
        });
    }

    /** @return array<string, string> */
    public static function link(SpecialRequest $request): array
    {
        return ['screen' => 'special_request', 'id' => $request->public_id];
    }

    private function lock(SpecialRequest $request): SpecialRequest
    {
        return SpecialRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
    }

    /** In review and assigned to the acting staff member (state machine §11: "the assigned staff member"). */
    private function lockForAssignee(SpecialRequest $request, User $actor): SpecialRequest
    {
        $locked = $this->lock($request);
        if ($locked->status !== Status::InReview) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'special_requests.not_in_review');
        }
        if ((int) $locked->assigned_to !== $actor->id) {
            throw new ApiException(ErrorCode::Forbidden->value, 403, 'special_requests.not_assignee');
        }

        return $locked;
    }
}
