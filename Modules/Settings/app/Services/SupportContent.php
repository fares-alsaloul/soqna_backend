<?php

namespace Modules\Settings\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Reviews\Services\ReviewService;
use Modules\Settings\Models\StoreSetting;

/**
 * Help pages, FAQ and the WhatsApp support number (D-37, D-137), kept in store settings.
 *
 * Plain text only (tags stripped, D-135). Arabic is required, English optional; readers get their language with
 * Arabic as the fallback (D-88). No ticket system (D-37). The values are entered by the owner.
 */
class SupportContent
{
    public function __construct(private readonly StoreSettings $settings, private readonly AuditLogger $audit) {}

    /** @return array{whatsapp: ?array{number: string, url: string}, faq: list<array{question: string, answer: string}>, pages: list<array{slug: string, title: string, body: string}>} */
    public function forReader(string $locale): array
    {
        $number = $this->settings->string('support.whatsapp');
        $pick = fn (array $t): string => (string) (($t[$locale] ?? null) ?: ($t['ar'] ?? ''));

        return [
            'whatsapp' => $number === null || $number === '' ? null : ['number' => $number, 'url' => 'https://wa.me/'.ltrim($number, '+')],
            'faq' => array_values(array_map(fn (array $q) => ['question' => $pick((array) $q['question']), 'answer' => $pick((array) $q['answer'])], (array) ($this->settings->raw('support.faq') ?? []))),
            'pages' => array_values(array_map(fn (array $p) => ['slug' => (string) $p['slug'], 'title' => $pick((array) $p['title']), 'body' => $pick((array) $p['body'])], (array) ($this->settings->raw('support.pages') ?? []))),
        ];
    }

    /** @return array{whatsapp: mixed, faq: mixed, pages: mixed} as stored, both languages */
    public function raw(): array
    {
        return ['whatsapp' => $this->settings->raw('support.whatsapp'), 'faq' => $this->settings->raw('support.faq'), 'pages' => $this->settings->raw('support.pages')];
    }

    /**
     * @param  array{whatsapp?: ?string, faq?: ?list<array<string, mixed>>, pages?: ?list<array<string, mixed>>}  $input  validated
     */
    public function update(array $input, User $staff): void
    {
        $before = $this->raw();
        $values = [];
        if (array_key_exists('whatsapp', $input)) {
            $values['support.whatsapp'] = $input['whatsapp'] === null || $input['whatsapp'] === '' ? null : (string) $input['whatsapp'];
        }
        if (array_key_exists('faq', $input)) {
            $values['support.faq'] = $input['faq'] === null ? null : array_map(fn (array $q) => [
                'question' => $this->texts((array) $q['question'], 500), 'answer' => $this->texts((array) $q['answer'], 5000),
            ], $input['faq']);
        }
        if (array_key_exists('pages', $input)) {
            $slugs = array_column((array) $input['pages'], 'slug');
            if (count($slugs) !== count(array_unique($slugs))) {
                throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['pages' => [__('support.duplicate_slug')]]);
            }
            $values['support.pages'] = $input['pages'] === null ? null : array_map(fn (array $p) => [
                'slug' => (string) $p['slug'], 'title' => $this->texts((array) $p['title'], 200), 'body' => $this->texts((array) $p['body'], 20000),
            ], $input['pages']);
        }

        DB::transaction(function () use ($values): void {
            foreach ($values as $key => $value) {
                StoreSetting::query()->where('setting_key', $key)->firstOrFail()->forceFill(['value' => $value])->save();
            }
        });
        $this->audit->record('settings.support_updated', null, before: $before, after: $this->raw(), actor: $staff);
    }

    /**
     * @param  array<string, mixed>  $texts
     * @return array<string, string> ar required, en optional, plain text
     */
    private function texts(array $texts, int $max): array
    {
        $out = [];
        foreach (['ar', 'en'] as $locale) {
            $clean = ReviewService::clean(isset($texts[$locale]) ? (string) $texts[$locale] : null, $max);
            if ($clean !== null) {
                $out[$locale] = mb_substr($clean, 0, $max);
            }
        }
        if (! isset($out['ar'])) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['ar' => [__('support.arabic_required')]]);
        }

        return $out;
    }
}
