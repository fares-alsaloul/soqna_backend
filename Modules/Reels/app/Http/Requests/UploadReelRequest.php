<?php

namespace Modules\Reels\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;
use Modules\Reels\Support\Mp4Inspector;
use Modules\Settings\Services\StoreSettings;

/**
 * POST /admin/reels (multipart/form-data, D-144, D-145, D-149).
 * MP4 only (type read from the bytes), size and duration within the settings, an image thumbnail,
 * one to ten distinct products and an optional primary product (default: the first).
 */
class UploadReelRequest extends FormRequest
{
    public const THUMBNAIL_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** Duration read from the file in after(), for the service. */
    public ?int $durationSeconds = null;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'video' => ['required', 'file'],
            'thumbnail' => ['required', 'file', 'mimes:jpeg,png,webp', 'max:'.(int) config('souqna.reels.thumbnail_max_kilobytes', 2048)],
            'product_ids' => ['required', 'array', 'min:1', 'max:10'],
            'product_ids.*' => ['required', 'string', 'size:26', 'distinct'],
            'primary_product_id' => ['sometimes', 'nullable', 'string', 'size:26', 'in_array:product_ids.*'],
            'sort_order' => ['sometimes', 'integer', 'min:-100000', 'max:100000'],
        ];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $this->checkThumbnail($validator);

            $video = $this->file('video');
            if (! $video instanceof UploadedFile || $validator->errors()->has('video')) {
                return;
            }
            $settings = app(StoreSettings::class);

            if ((new \finfo(FILEINFO_MIME_TYPE))->file($video->getRealPath()) !== 'video/mp4') {
                $validator->errors()->add('video', __('reels.video_type'));

                return;
            }
            $maxMb = $settings->int('reels.max_size_mb');
            if ($maxMb !== null && (int) $video->getSize() > $maxMb * 1024 * 1024) {
                $validator->errors()->add('video', __('reels.video_too_large', ['max' => $maxMb]));

                return;
            }
            $duration = Mp4Inspector::durationSeconds($video->getRealPath());
            if ($duration === null) {
                $validator->errors()->add('video', __('reels.video_unreadable'));

                return;
            }
            $maxSeconds = $settings->int('reels.max_duration_seconds');
            if ($maxSeconds !== null && $duration > $maxSeconds) {
                $validator->errors()->add('video', __('reels.video_too_long', ['max' => $maxSeconds]));

                return;
            }
            $this->durationSeconds = $duration;
        }];
    }

    private function checkThumbnail(Validator $validator): void
    {
        $file = $this->file('thumbnail');
        if (! $file instanceof UploadedFile || $validator->errors()->has('thumbnail')) {
            return;
        }
        if (! in_array((new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()), self::THUMBNAIL_TYPES, true)) {
            $validator->errors()->add('thumbnail', __('validation.mimes', ['attribute' => 'thumbnail', 'values' => 'jpeg, png, webp']));
        }
    }
}
