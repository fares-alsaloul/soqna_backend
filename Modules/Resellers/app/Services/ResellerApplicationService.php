<?php

namespace Modules\Resellers\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Files\Enums\PrivateFilePurpose;
use Modules\Files\Models\PrivateFile;
use Modules\Resellers\Enums\ResellerApplicationStatus as Status;
use Modules\Resellers\Events\ResellerApplicationSubmitted;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Throwable;

/**
 * The applicant side of joining as a marketer (P11, D-34, state machine §1).
 *
 * - One open application (pending or changes_requested) per user, enforced by uq_reseller_app_one_open.
 * - After a rejection a NEW application is created (BR-187) once reapply_allowed_at has passed (BR-186).
 * - After "changes requested" the same application is edited and goes back to pending.
 */
class ResellerApplicationService
{
    private const ID_PROOF_DISK = 'local';

    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  array<string, mixed>  $fields */
    public function submit(User $user, array $fields, ?UploadedFile $idProof): ResellerApplication
    {
        if (ResellerProfile::query()->where('user_id', $user->id)->exists()) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'resellers.already_marketer');
        }
        if ($this->openApplication($user) !== null) {
            throw new ApiException('RESELLER_APPLICATION_PENDING', 409, 'resellers.application_pending');
        }

        $lastRejected = ResellerApplication::query()->where('user_id', $user->id)->where('status', Status::Rejected)->latest('id')->first();
        if ($lastRejected?->reapply_allowed_at !== null && $lastRejected->reapply_allowed_at->isFuture()) {
            throw new ApiException('RESELLER_REAPPLY_TOO_SOON', 409, 'resellers.reapply_too_soon', [
                'date' => $lastRejected->reapply_allowed_at->toDateString(),
            ]);
        }

        $stored = [];
        try {
            $application = DB::transaction(function () use ($user, $fields, $idProof, &$stored): ResellerApplication {
                $application = new ResellerApplication;
                $application->forceFill(array_merge($this->columns($fields), [
                    'user_id' => $user->id,
                    'status' => Status::Pending,
                    'id_proof_file_id' => $idProof === null ? null : $this->storeIdProof($user, $idProof, $stored)->id,
                ]))->save();

                return $application;
            });
        } catch (QueryException $e) {
            Storage::disk(self::ID_PROOF_DISK)->delete($stored);
            // A parallel request created the open application first (unique open_guard).
            $raced = ResellerApplication::query()->where('user_id', $user->id)
                ->whereIn('status', [Status::Pending, Status::ChangesRequested])->exists();
            if ($raced) {
                throw new ApiException('RESELLER_APPLICATION_PENDING', 409, 'resellers.application_pending');
            }
            throw $e;
        } catch (Throwable $e) {
            Storage::disk(self::ID_PROOF_DISK)->delete($stored);
            throw $e;
        }

        $this->audit->record('reseller_applications.submitted', $application, actor: $user);
        ResellerApplicationSubmitted::dispatch($application);

        return $application->refresh();
    }

    /**
     * Resubmits the open application after the review asked for changes. Only allowed in changes_requested.
     *
     * @param  array<string, mixed>  $fields
     */
    public function resubmit(User $user, array $fields, ?UploadedFile $idProof): ResellerApplication
    {
        $stored = [];

        try {
            $application = DB::transaction(function () use ($user, $fields, $idProof, &$stored): ResellerApplication {
                $application = ResellerApplication::query()->where('user_id', $user->id)
                    ->whereIn('status', [Status::Pending, Status::ChangesRequested])->lockForUpdate()->first();

                if ($application === null || $application->status !== Status::ChangesRequested) {
                    throw new ApiException(ErrorCode::ConflictState->value, 409, 'resellers.no_changes_requested');
                }

                $application->forceFill($this->columns($fields));
                if ($idProof !== null) {
                    $application->forceFill(['id_proof_file_id' => $this->storeIdProof($user, $idProof, $stored)->id]);
                }
                // The review note stays until the next decision, so the applicant still sees what was asked.
                $application->forceFill(['status' => Status::Pending])->save();

                return $application;
            });
        } catch (Throwable $e) {
            Storage::disk(self::ID_PROOF_DISK)->delete($stored);
            throw $e;
        }

        $this->audit->record('reseller_applications.resubmitted', $application, before: ['status' => Status::ChangesRequested->value], after: ['status' => Status::Pending->value], actor: $user);
        ResellerApplicationSubmitted::dispatch($application);

        return $application->refresh();
    }

    /** The user's latest application, whatever its status. */
    public function latest(User $user): ?ResellerApplication
    {
        return ResellerApplication::query()->where('user_id', $user->id)->latest('id')->first();
    }

    public function openApplication(User $user): ?ResellerApplication
    {
        return ResellerApplication::query()->where('user_id', $user->id)
            ->whereIn('status', [Status::Pending, Status::ChangesRequested])->first();
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function columns(array $fields): array
    {
        return array_intersect_key($fields, array_flip(['full_name', 'phone', 'city', 'email', 'marketing_channels', 'additional_info']));
    }

    /** @param  list<string>  $stored  paths written, for clean-up on failure */
    private function storeIdProof(User $user, UploadedFile $file, array &$stored): PrivateFile
    {
        // Type from the bytes (checked in ApplicationRequest), not from the client.
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $extension = match ($mime) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $path = 'reseller-id-proofs/'.Str::lower((string) Str::ulid()).'.'.$extension;
        Storage::disk(self::ID_PROOF_DISK)->put($path, (string) file_get_contents($file->getRealPath()));
        $stored[] = $path;

        $private = new PrivateFile;
        $private->forceFill([
            'purpose' => PrivateFilePurpose::ResellerIdProof,
            'disk' => self::ID_PROOF_DISK,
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
