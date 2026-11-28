<?php

namespace Modules\Payments\Services;

use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Payments\Models\PaymentReceivingWallet;
use Throwable;

/**
 * The logo of a receiving wallet (D-170), shown beside its number at checkout and on the order page.
 * Kept whole (never cropped), scaled down to fit 256 × 256, saved as WebP at wallets/{id}/{name}.webp on the
 * catalogue image disk. Replacing or removing it deletes the old file.
 */
class WalletLogoService
{
    public const MAX_SIDE = 256;

    public const MIN_SIDE = 48;

    public function __construct(private readonly AuditLogger $audit) {}

    public function upload(PaymentReceivingWallet $wallet, UploadedFile $file): PaymentReceivingWallet
    {
        try {
            $image = (new ImageManager(new Driver))->read($file->getRealPath());
        } catch (Throwable) {
            throw $this->invalid(__('payments.logo_invalid'));
        }
        if (min($image->width(), $image->height()) < self::MIN_SIDE) {
            throw $this->invalid(__('payments.logo_too_small', ['min' => self::MIN_SIDE]));
        }

        $binary = (string) $image->scaleDown(self::MAX_SIDE, self::MAX_SIDE)->toWebp(90);
        $disk = Storage::disk((string) config('souqna.catalog.images.disk'));
        $path = 'wallets/'.$wallet->id.'/'.Str::lower((string) Str::ulid()).'.webp';
        $disk->put($path, $binary);

        $old = $wallet->logo_path;
        try {
            $wallet->forceFill(['logo_path' => $path])->save();
        } catch (Throwable $e) {
            $disk->delete($path);
            throw $e;
        }
        if ($old !== null && $old !== '') {
            $disk->delete($old);
        }

        $this->audit->record('payments.receiving_wallet_logo_uploaded', $wallet, before: ['logo_path' => $old], after: ['logo_path' => $path]);

        return $wallet->refresh();
    }

    public function remove(PaymentReceivingWallet $wallet): PaymentReceivingWallet
    {
        $old = $wallet->logo_path;
        if ($old === null || $old === '') {
            return $wallet;
        }

        $wallet->forceFill(['logo_path' => null])->save();
        Storage::disk((string) config('souqna.catalog.images.disk'))->delete($old);
        $this->audit->record('payments.receiving_wallet_logo_removed', $wallet, before: ['logo_path' => $old]);

        return $wallet->refresh();
    }

    private function invalid(string $message): ApiException
    {
        return new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['logo' => [$message]]);
    }
}
