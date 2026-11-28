<?php

namespace Tests\Feature\Resellers;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Modules\Resellers\Enums\ResellerApplicationStatus as Status;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Tests\Feature\Auth\AuthTestCase;

/** P11 batch 1, prompt test 4: apply, no double application, reapply after rejection keeps the history. */
class ResellerApplicationTest extends AuthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'full_name' => 'سارة أحمد',
            'phone' => '771234567',
            'city' => 'صنعاء',
            'email' => 'sara@example.test',
            'marketing_channels' => ['whatsapp', 'instagram'],
            'additional_info' => 'أسوّق للأدوات المنزلية',
        ], $overrides);
    }

    private function reject(ResellerApplication $application, Carbon $reapplyAt): void
    {
        $application->forceFill([
            'status' => Status::Rejected, 'review_note' => 'بيانات ناقصة', 'reviewed_at' => now(), 'reapply_allowed_at' => $reapplyAt,
        ])->save();
    }

    public function test_customer_applies_and_sees_the_status(): void
    {
        $user = $this->customer();

        $this->bearer($user)->postJson('/api/v1/reseller-applications', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.phone', '+967771234567')
            ->assertJsonPath('data.has_id_proof', false);

        $this->bearer($user)->getJson('/api/v1/reseller-applications/current')->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertDatabaseHas('audit_logs', ['action' => 'reseller_applications.submitted']);

        // Applying grants nothing.
        $this->assertFalse(ResellerProfile::query()->where('user_id', $user->id)->exists());
    }

    public function test_required_fields(): void
    {
        $this->bearer($this->customer())->postJson('/api/v1/reseller-applications', ['full_name' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['full_name', 'phone', 'city', 'marketing_channels'], 'errors');
    }

    public function test_second_open_application_is_rejected(): void
    {
        $user = $this->customer();
        $this->bearer($user)->postJson('/api/v1/reseller-applications', $this->payload())->assertCreated();

        $this->bearer($user)->postJson('/api/v1/reseller-applications', $this->payload())
            ->assertConflict()->assertJsonPath('code', 'RESELLER_APPLICATION_PENDING');
        $this->assertSame(1, ResellerApplication::query()->where('user_id', $user->id)->count());
    }

    public function test_database_allows_only_one_open_application(): void
    {
        $user = $this->customer();
        ResellerApplication::factory()->create(['user_id' => $user->id, 'status' => Status::Pending]);

        $this->expectException(QueryException::class);
        ResellerApplication::factory()->create(['user_id' => $user->id, 'status' => Status::ChangesRequested, 'review_note' => 'x']);
    }

    public function test_reapply_after_rejection_waits_then_creates_a_new_application(): void
    {
        $user = $this->customer();
        $id = $this->bearer($user)->postJson('/api/v1/reseller-applications', $this->payload())->json('data.id');
        $first = ResellerApplication::query()->where('public_id', $id)->firstOrFail();
        $this->reject($first, now()->addDays(7));

        $this->bearer($user)->postJson('/api/v1/reseller-applications', $this->payload())
            ->assertConflict()->assertJsonPath('code', 'RESELLER_REAPPLY_TOO_SOON')->assertJsonPath('message', fn (string $m) => str_contains($m, now()->addDays(7)->toDateString()));

        Carbon::setTestNow(now()->addDays(7)->addMinute());
        $this->bearer($user)->postJson('/api/v1/reseller-applications', $this->payload(['city' => 'عدن']))->assertCreated();
        Carbon::setTestNow();

        // The rejected application and its reason stay (BR-187).
        $this->assertSame(2, ResellerApplication::query()->where('user_id', $user->id)->count());
        $this->assertSame('بيانات ناقصة', $first->refresh()->review_note);
        $this->bearer($user)->getJson('/api/v1/reseller-applications/current')->assertJsonPath('data.city', 'عدن');
    }

    public function test_changes_requested_then_resubmit_returns_to_pending(): void
    {
        $user = $this->customer();
        $this->bearer($user)->postJson('/api/v1/reseller-applications', $this->payload())->assertCreated();

        // Not allowed while pending.
        $this->bearer($user)->patchJson('/api/v1/reseller-applications/current', ['city' => 'تعز'])->assertConflict();

        $application = ResellerApplication::query()->where('user_id', $user->id)->firstOrFail();
        $application->forceFill(['status' => Status::ChangesRequested, 'review_note' => 'أرفق إثبات الهوية'])->save();

        $this->bearer($user)->getJson('/api/v1/reseller-applications/current')->assertJsonPath('data.review_note', 'أرفق إثبات الهوية');

        $this->bearer($user)->patch('/api/v1/reseller-applications/current', [
            'city' => 'تعز',
            'id_proof' => UploadedFile::fake()->createWithContent('id.pdf', "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n"),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.city', 'تعز')
            ->assertJsonPath('data.has_id_proof', true);

        $this->assertSame(1, ResellerApplication::query()->where('user_id', $user->id)->count());
    }

    public function test_id_proof_is_private_and_content_checked(): void
    {
        $user = $this->customer();

        $this->bearer($user)->post('/api/v1/reseller-applications', $this->payload([
            'id_proof' => UploadedFile::fake()->createWithContent('id.jpg', 'not an image'),
        ]), ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('id_proof', 'errors');

        $response = $this->bearer($user)->post('/api/v1/reseller-applications', $this->payload([
            'id_proof' => UploadedFile::fake()->image('id.jpg', 600, 400),
        ]), ['Accept' => 'application/json'])->assertCreated();

        $this->assertDatabaseHas('private_files', ['purpose' => 'reseller_id_proof', 'disk' => 'local']);
        $this->assertCount(1, Storage::disk('local')->allFiles('reseller-id-proofs'));
        // No path or URL reaches the applicant.
        $this->assertStringNotContainsString('reseller-id-proofs', (string) $response->getContent());
        $this->assertStringNotContainsString('/storage/', (string) $response->getContent());
    }

    public function test_approved_marketer_cannot_apply_again(): void
    {
        $user = $this->userWithRoles(['customer', 'reseller']);
        $application = ResellerApplication::factory()->create(['user_id' => $user->id, 'status' => Status::Approved]);
        ResellerProfile::factory()->create(['user_id' => $user->id, 'application_id' => $application->id]);

        $this->bearer($user)->postJson('/api/v1/reseller-applications', $this->payload())->assertConflict();
    }

    public function test_each_user_sees_only_their_own_application(): void
    {
        $a = $this->customer();
        $b = $this->customer();
        $this->bearer($a)->postJson('/api/v1/reseller-applications', $this->payload(['full_name' => 'المتقدم أ']))->assertCreated();

        $this->bearer($b)->getJson('/api/v1/reseller-applications/current')->assertNotFound();
        $this->bearer($b)->patchJson('/api/v1/reseller-applications/current', ['city' => 'x'])->assertConflict();
        $this->assertSame('المتقدم أ', ResellerApplication::query()->where('user_id', $a->id)->value('full_name'));
    }

    public function test_staff_and_guests_cannot_apply(): void
    {
        $this->postJson('/api/v1/reseller-applications', $this->payload())->assertUnauthorized();

        /** @var User $staff */
        $staff = $this->userWithRoles(['orders_officer']);
        $this->bearer($staff)->postJson('/api/v1/reseller-applications', $this->payload())->assertForbidden();
    }
}
