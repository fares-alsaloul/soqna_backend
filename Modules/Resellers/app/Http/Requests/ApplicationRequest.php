<?php

namespace Modules\Resellers\Http\Requests;

use App\Http\Requests\Concerns\NormalizesPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * POST /reseller-applications (new application) and PATCH /reseller-applications/current
 * (resubmission after "changes requested"). Fields from D-34; the ID proof is optional ("when needed").
 * multipart/form-data when a file is attached.
 */
class ApplicationRequest extends FormRequest
{
    use NormalizesPhone;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'full_name' => [$required, 'string', 'min:3', 'max:150'],
            'phone' => [$required, 'string', self::PHONE_RULE],
            'city' => [$required, 'string', 'max:100'],
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:190'],
            'marketing_channels' => [$required, 'array', 'min:1', 'max:10'],
            'marketing_channels.*' => ['required', 'string', 'distinct', 'max:100'],
            'additional_info' => ['sometimes', 'nullable', 'string', 'max:2000'],
            // Content-checked (finfo), private disk only, never a public URL.
            'id_proof' => ['sometimes', 'file', 'mimes:jpeg,png,webp,pdf', 'max:5120'],
        ];
    }

    /**
     * Reads the type from the file's bytes (finfo), not from the name or the client's Content-Type.
     *
     * @return list<\Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $file = $this->file('id_proof');
            if (! $file instanceof UploadedFile || $validator->errors()->has('id_proof')) {
                return;
            }

            $type = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
            if (! in_array($type, self::ID_PROOF_TYPES, true)) {
                $validator->errors()->add('id_proof', __('validation.mimes', ['attribute' => 'id_proof', 'values' => 'jpeg, png, webp, pdf']));
            }
        }];
    }

    public const ID_PROOF_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    /** @return array<string, mixed> */
    public function fields(): array
    {
        return $this->safe()->except(['id_proof']);
    }
}
