<?php

namespace Modules\SpecialRequests\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * POST /special-requests (multipart/form-data). Image(s) or a description, at least one (D-140):
 * up to 5 JPEG, PNG or WebP images, 5 MB each, type read from the bytes.
 */
class SubmitSpecialRequest extends FormRequest
{
    public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'description' => ['nullable', 'string', 'max:2000', 'required_without:images'],
            'images' => ['nullable', 'array', 'max:5', 'required_without:description'],
            'images.*' => ['file', 'mimes:jpeg,png,webp', 'max:5120'],
        ];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach ($this->images() as $index => $file) {
                if ($validator->errors()->has("images.{$index}")) {
                    continue;
                }
                $type = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
                if (! in_array($type, self::IMAGE_TYPES, true)) {
                    $validator->errors()->add("images.{$index}", __('validation.mimes', ['attribute' => "images.{$index}", 'values' => 'jpeg, png, webp']));
                }
            }
        }];
    }

    /** @return list<UploadedFile> */
    public function images(): array
    {
        $files = $this->file('images');

        return is_array($files) ? array_values($files) : [];
    }
}
