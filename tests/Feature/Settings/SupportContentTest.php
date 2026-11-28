<?php

namespace Tests\Feature\Settings;

use Tests\Feature\Auth\AuthTestCase;

/** P19 batch 3: help pages, FAQ and WhatsApp support from store settings (D-37, D-137). No tickets. */
class SupportContentTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    /** @return array<string, mixed> */
    private function content(): array
    {
        return [
            'whatsapp' => '+967771234567',
            'faq' => [
                ['question' => ['ar' => 'كم مدة التوصيل؟', 'en' => 'How long is delivery?'], 'answer' => ['ar' => 'من يوم إلى <b>ثلاثة</b> أيام.', 'en' => 'One to three days.']],
                ['question' => ['ar' => 'هل يمكنني الإرجاع؟'], 'answer' => ['ar' => 'نعم خلال 7 أيام.']],
            ],
            'pages' => [
                ['slug' => 'return-policy', 'title' => ['ar' => 'سياسة الإرجاع', 'en' => 'Return policy'], 'body' => ['ar' => "سطر أول\nسطر ثانٍ<script>x</script>", 'en' => 'Returns within 7 days.']],
            ],
        ];
    }

    public function test_empty_until_the_owner_enters_it(): void
    {
        $this->getJson('/api/v1/support')->assertOk()->assertJsonPath('data', ['whatsapp' => null, 'faq' => [], 'pages' => []]);
    }

    public function test_the_system_admin_edits_and_readers_get_their_language(): void
    {
        $this->actingAsStaff($this->userWithRoles(['system_admin']));
        $this->putJson('/api/v1/admin/support', $this->content(), self::ORIGIN)->assertOk()
            ->assertJsonPath('data.faq.0.answer.ar', 'من يوم إلى ثلاثة أيام.')
            ->assertJsonPath('data.pages.0.body.ar', "سطر أول\nسطر ثانٍx");
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.support_updated']);
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/support', ['Accept-Language' => 'ar'])->assertOk()
            ->assertJsonPath('data.whatsapp', ['number' => '+967771234567', 'url' => 'https://wa.me/967771234567'])
            ->assertJsonPath('data.faq.0.question', 'كم مدة التوصيل؟')
            ->assertJsonPath('data.pages.0', ['slug' => 'return-policy', 'title' => 'سياسة الإرجاع', 'body' => "سطر أول\nسطر ثانٍx"]);
        $this->getJson('/api/v1/support', ['Accept-Language' => 'en'])
            ->assertJsonPath('data.faq.0.answer', 'One to three days.')
            ->assertJsonPath('data.faq.1.question', 'هل يمكنني الإرجاع؟'); // no English: Arabic fallback

        // Partial update: only WhatsApp cleared, the rest kept.
        $this->actingAsStaff($this->userWithRoles(['system_admin']));
        $this->putJson('/api/v1/admin/support', ['whatsapp' => null], self::ORIGIN)->assertOk()->assertJsonPath('data.whatsapp', null)->assertJsonCount(2, 'data.faq');
    }

    public function test_input_is_validated(): void
    {
        $this->actingAsStaff($this->userWithRoles(['system_admin']));

        $this->putJson('/api/v1/admin/support', ['whatsapp' => '777123'], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('whatsapp');
        $this->putJson('/api/v1/admin/support', ['faq' => [['question' => ['en' => 'Only English'], 'answer' => ['en' => 'x']]]], self::ORIGIN)
            ->assertUnprocessable()->assertJsonValidationErrors('ar');
        $this->putJson('/api/v1/admin/support', ['pages' => [['slug' => 'Bad Slug', 'title' => ['ar' => 'x'], 'body' => ['ar' => 'y']]]], self::ORIGIN)
            ->assertUnprocessable()->assertJsonValidationErrors('pages.0.slug');
        $page = ['slug' => 'terms', 'title' => ['ar' => 'الشروط'], 'body' => ['ar' => 'نص']];
        $this->putJson('/api/v1/admin/support', ['pages' => [$page, $page]], self::ORIGIN)->assertUnprocessable()->assertJsonValidationErrors('pages');
    }

    public function test_only_settings_manage_edits(): void
    {
        foreach (['store_admin', 'customer_service', 'finance_staff'] as $role) {
            $this->actingAsStaff($this->userWithRoles([$role]));
            $this->putJson('/api/v1/admin/support', ['whatsapp' => '+967771234567'], self::ORIGIN)->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->bearer($this->customer())->putJson('/api/v1/admin/support', ['whatsapp' => '+967771234567'])->assertForbidden();
        $this->getJson('/api/v1/support')->assertJsonPath('data.whatsapp', null);
    }
}
