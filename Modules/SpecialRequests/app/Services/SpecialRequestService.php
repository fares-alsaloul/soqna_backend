<?php

namespace Modules\SpecialRequests\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Files\Enums\PrivateFilePurpose;
use Modules\Files\Models\PrivateFile;
use Modules\Notifications\Services\Notifier;
use Modules\Settings\Services\StoreSettings;
use Modules\SpecialRequests\Enums\SpecialRequestOfferStatus as OfferStatus;
use Modules\SpecialRequests\Enums\SpecialRequestStatus as Status;
use Modules\SpecialRequests\Models\SpecialRequest;
use Modules\SpecialRequests\Models\SpecialRequestImage;
use Modules\SpecialRequests\Models\SpecialRequestOffer;
use Modules\SpecialRequests\Models\SpecialRequestStatusHistory;
use Throwable;

/**
 * The customer side of a special request (P19b, FR-114, FR-115, state machine §11).
 *
 * - Image(s) or a description, at least one (D-140). Images are private files (BR-197).
 * - At most special_requests.max_open_per_user open requests: submitted, in_review or offered (BR-204, D-138).
 * - No stock, money, commission or attribution at any point (BR-196, BR-205).
 * - Every transition writes a status history row.
 */
class SpecialRequestService
{
    public const IMAGE_DISK = 'local';

    /** @var list<Status> */
    public const OPEN = [Status::Submitted, Status::InReview, Status::Offered];

    public function __construct(
        private readonly StoreSettings $settings,
        private readonly Notifier $notifier,
    ) {}

    /** @param  list<UploadedFile>  $images */
    /** D-167: the staff who handle special requests are told of a new one. */
    private function tellStaff(SpecialRequest $request): void
    {
        try {
            app(Notifier::class)->notifyPermission('special_requests.manage', 'staff_special_request', [],
                ['screen' => 'admin_special_request', 'id' => (string) $request->public_id], "staff:special-request:{$request->id}:submitted");
        } catch (Throwable $e) {
            report($e); // a notice never fails the request
        }
    }

    public function submit(User $user, ?string $description, array $images): SpecialRequest
    {
        $description = trim((string) $description);
        if ($description === '' && $images === []) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'special_requests.image_or_description', errors: [
                'description' => [__('special_requests.image_or_description')],
            ]);
        }

        $stored = [];
        try {
            $request = DB::transaction(function () use ($user, $description, $images, &$stored): SpecialRequest {
                // Serialises one user's submissions so two parallel requests cannot both pass the limit.
                User::query()->whereKey($user->id)->lockForUpdate()->first();

                $limit = $this->settings->int('special_requests.max_open_per_user');
                $open = SpecialRequest::query()->where('user_id', $user->id)->whereIn('status', self::OPEN)->count();
                if ($limit !== null && $open >= $limit) {
                    throw new ApiException('SPECIAL_REQUEST_LIMIT_REACHED', 409, 'special_requests.limit_reached', ['limit' => $limit]);
                }

                $request = new SpecialRequest;
                $request->forceFill([
                    'user_id' => $user->id,
                    'description' => $description,
                    'status' => Status::Submitted,
                ])->save();

                foreach ($images as $image) {
                    $file = $this->storeImage($user, $image, $stored);
                    SpecialRequestImage::query()->create(['special_request_id' => $request->id, 'file_id' => $file->id]);
                }
                $this->history($request, null, Status::Submitted, $user);

                return $request;
            });
        } catch (Throwable $e) {
            Storage::disk(self::IMAGE_DISK)->delete($stored);
            throw $e;
        }

        $this->tellStaff($request);

        return $request->refresh();
    }

    /** Cancel by the customer, before any offer (submitted or in_review). */
    public function cancel(User $user, SpecialRequest $request): SpecialRequest
    {
        return DB::transaction(function () use ($user, $request): SpecialRequest {
            $locked = SpecialRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [Status::Submitted, Status::InReview], true)) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'special_requests.not_cancellable');
            }
            $from = $locked->status;
            $locked->forceFill(['status' => Status::Cancelled])->save();
            $this->history($locked, $from, Status::Cancelled, $user);

            return $locked;
        });
    }

    /**
     * The customer accepts or declines the sent offer before its deadline (D-76, no deposit). The assigned staff member
     * is told in-app. Accepting reserves nothing and charges nothing: the team links a catalog product next (BR-203).
     */
    public function respond(User $user, SpecialRequest $request, bool $accept): SpecialRequest
    {
        $result = DB::transaction(function () use ($user, $request, $accept): array {
            $locked = SpecialRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $offer = SpecialRequestOffer::query()->where('special_request_id', $locked->id)->where('status', OfferStatus::Sent)
                ->lockForUpdate()->latest('id')->first();
            if ($locked->status !== Status::Offered || $offer === null) {
                throw new ApiException(ErrorCode::ConflictState->value, 409, 'special_requests.no_open_offer');
            }
            if ($offer->response_deadline_at->isPast()) {
                return [null, true]; // expired: marked below, outside this rolled-back attempt
            }

            $to = $accept ? Status::Accepted : Status::Declined;
            $offer->forceFill(['status' => $accept ? OfferStatus::Accepted : OfferStatus::Declined, 'responded_at' => now()])->save();
            $locked->forceFill(['status' => $to])->save();
            $this->history($locked, Status::Offered, $to, $user);

            if ($locked->assigned_to !== null) {
                $this->notifier->notify((int) $locked->assigned_to, $accept ? 'special_request_accepted' : 'special_request_declined',
                    ['request' => self::ref($locked)], ['screen' => 'admin_special_request', 'id' => $locked->public_id],
                    'special_request_response:'.$offer->id, push: false);
            }

            return [$locked, false];
        });

        if ($result[1]) {
            $this->expire($request->id);
            throw new ApiException('SPECIAL_REQUEST_OFFER_EXPIRED', 409, 'special_requests.offer_expired');
        }

        return $result[0];
    }

    /**
     * Moves a sent offer past its deadline to expired, and its request from offered to expired (D-139).
     * Safe to call twice: the second call finds nothing to change.
     */
    public function expire(int $requestId): bool
    {
        return DB::transaction(function () use ($requestId): bool {
            $locked = SpecialRequest::query()->whereKey($requestId)->lockForUpdate()->first();
            if ($locked === null || $locked->status !== Status::Offered) {
                return false;
            }
            $due = SpecialRequestOffer::query()->where('special_request_id', $locked->id)->where('status', OfferStatus::Sent)
                ->where('response_deadline_at', '<=', now())->lockForUpdate()->get();
            if ($due->isEmpty()) {
                return false;
            }
            foreach ($due as $offer) {
                $offer->forceFill(['status' => OfferStatus::Expired])->save();
            }
            $locked->forceFill(['status' => Status::Expired])->save();
            $this->history($locked, Status::Offered, Status::Expired, null);

            return true;
        });
    }

    /** A short reference for notifications: the last 8 characters of the public id. */
    public static function ref(SpecialRequest $request): string
    {
        return strtoupper(substr($request->public_id, -8));
    }

    /** The customer's own request by public id; another user's request is 404 (IDOR). */
    public function own(User $user, string $publicId): SpecialRequest
    {
        $request = SpecialRequest::query()->where('public_id', $publicId)->where('user_id', $user->id)->first();
        if ($request === null) {
            throw new ApiException(ErrorCode::NotFound->value, 404, 'special_requests.not_found');
        }

        return $request;
    }

    public function history(SpecialRequest $request, ?Status $from, Status $to, ?User $actor, ?string $note = null): void
    {
        SpecialRequestStatusHistory::query()->create([
            'special_request_id' => $request->id,
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'actor_id' => $actor?->id,
            'note' => $note,
        ]);
    }

    /** @param  list<string>  $stored  paths written, for clean-up on failure */
    private function storeImage(User $user, UploadedFile $file, array &$stored): PrivateFile
    {
        // Type from the bytes (checked in SubmitSpecialRequest), not from the client.
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $extension = match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $path = 'special-request-images/'.Str::lower((string) Str::ulid()).'.'.$extension;
        Storage::disk(self::IMAGE_DISK)->put($path, (string) file_get_contents($file->getRealPath()));
        $stored[] = $path;

        $private = new PrivateFile;
        $private->forceFill([
            'purpose' => PrivateFilePurpose::SpecialRequestImage,
            'disk' => self::IMAGE_DISK,
            'path' => $path,
            'original_name' => Str::limit($file->getClientOriginalName(), 250, ''),
            'mime_type' => $mime,
            'size_bytes' => (int) $file->getSize(),
            'sha256' => hash_file('sha256', $file->getRealPath()),
            'uploaded_by' => $user->id,
        ])->save();

        return $private;
    }
}
