<?php

namespace Modules\Promotions\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Promotions\Enums\PromoAudience;
use Modules\Promotions\Enums\PromoFrequency;
use Modules\Promotions\Enums\PromoLinkType;
use Modules\Promotions\Enums\PromoPlacement;

/** Create (POST, multipart with the images) or change (PATCH, JSON, any subset) a promo ad (D-162). */
class PromoAdRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route's permission:promotions.manage decides
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $required = $creating ? 'required' : 'sometimes';
        $kb = (int) config('promotions.images.max_kilobytes');
        $linked = fn () => ! in_array($this->input('link_type', 'none'), ['none', null], true);

        return [
            'name' => [$required, 'string', 'min:2', 'max:150'],
            'placement' => ['sometimes', Rule::enum(PromoPlacement::class)],
            'link_type' => ['sometimes', Rule::enum(PromoLinkType::class)],
            'link_value' => ['nullable', 'string', 'max:500', Rule::requiredIf($linked)],
            'audience' => ['sometimes', Rule::enum(PromoAudience::class)],
            'frequency' => ['sometimes', Rule::enum(PromoFrequency::class)],
            'frequency_days' => ['nullable', 'integer', 'min:2', 'max:90', 'required_if:frequency,every_n_days'],
            'auto_close_seconds' => ['sometimes', 'integer', 'min:0', 'max:60'],
            'starts_at' => [$required, 'date'],
            'ends_at' => $creating ? ['nullable', 'date', 'after:starts_at'] : ['nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', 'integer', 'min:-1000', 'max:1000'],
            'remove_image_en' => ['sometimes', 'boolean'],
            // "mimes" checks the content (finfo); the service also decodes each file.
            'image' => $creating ? ['required', 'file', 'mimes:jpeg,png,webp', "max:$kb"] : ['prohibited'],
            'image_en' => $creating ? ['nullable', 'file', 'mimes:jpeg,png,webp', "max:$kb"] : ['prohibited'],
        ];
    }
}
