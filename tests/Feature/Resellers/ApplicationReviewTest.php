<?php

namespace Tests\Feature\Resellers;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Auth\Services\PermissionService;
use Modules\Files\Models\PrivateFile;
use Modules\Resellers\Enums\ResellerApplicationStatus as Status;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Events\ResellerApplicationApproved;
use Modules\Resellers\Events\ResellerApplicationChangesRequested;
use Modules\Resellers\Events\ResellerApplicationRejected;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Resellers\Services\ResellerEligibility;
use Tests\Feature\Auth\AuthTestCase;

/** P11 batch 2, prompt test 5: approval grants the role and creates the profile; rejection grants nothing; changes go back. */
class ApplicationReviewTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private User $applicant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->applicant = $this->customer();
    }

    protected function tearDown(): void
    {
        // The signed-link test needs the real private disk (Storage::fake has no signed URLs): remove what this test wrote.
        foreach (PrivateFile::query()->pluck('path') as $path) {
            Storage::disk('local')->delete($path);
        }

        parent::tearDown();
    }

    private function apply(array $extra = []): string
    {
        $this->app['auth']->forgetGuards();

        return $this->bearer($this->applicant)->post('/api/v1/reseller-applications', array_merge([
            'full_name' => 'سارة أحمد', 'phone' => '771234567', 'city' => 'صنعاء', 'marketing_channels' => ['whatsapp'],
        ], $extra), ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    private function admin(): static
    {
        return $this->actingAsStaff($this->userWithRoles(['system_admin']));
    }

    private function decide(string $id, string $decision, ?string $note = null): TestResponse
    {
        return $this->postJson("/api/v1/admin/reseller-applications/{$id}/decision", array_filter(['decision' => $decision, 'note' => $note]), self::ORIGIN);
    }

    private function roles(User $user): array
    {
        app(PermissionService::class)->flush();

        return app(PermissionService::class)->rolesFor($user->refresh());
    }

    public function test_approval_grants_the_role_and_creates_the_profile(): void
    {
        Event::fake([ResellerApplicationApproved::class]);
        $id = $this->apply();

        $this->admin()->decide($id, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');

        $profile = ResellerProfile::query()->where('user_id', $this->applicant->id)->firstOrFail();
        $this->assertSame(ResellerProfileStatus::Active, $profile->status);
        $this->assertEqualsCanonicalizing(['customer', 'reseller'], $this->roles($this->applicant));
        $this->assertTrue(app(ResellerEligibility::class)->isActive($this->applicant));

        Event::assertDispatched(ResellerApplicationApproved::class);
        $this->assertDatabaseHas('audit_logs', ['action' => 'reseller_applications.approved']);
    }

    public function test_rejection_grants_nothing_and_sets_the_reapply_date(): void
    {
        Event::fake([ResellerApplicationRejected::class]);
        $id = $this->apply();

        $this->admin()->decide($id, 'reject')->assertUnprocessable()->assertJsonValidationErrors('note', 'errors');
        $this->decide($id, 'reject', 'لم تُستوفَ الشروط')->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.review_note', 'لم تُستوفَ الشروط');

        $application = ResellerApplication::query()->where('public_id', $id)->firstOrFail();
        $this->assertSame(now()->addDays(7)->toDateString(), $application->reapply_allowed_at?->toDateString());
        $this->assertFalse(ResellerProfile::query()->where('user_id', $this->applicant->id)->exists());
        $this->assertSame(['customer'], $this->roles($this->applicant));
        Event::assertDispatched(ResellerApplicationRejected::class);
    }

    public function test_request_changes_sends_the_application_back(): void
    {
        Event::fake([ResellerApplicationChangesRequested::class]);
        $id = $this->apply();

        $this->admin()->decide($id, 'request_changes', 'أرفق إثبات الهوية')->assertOk()->assertJsonPath('data.status', 'changes_requested');
        Event::assertDispatched(ResellerApplicationChangesRequested::class);

        // The applicant sees the note and resubmits; it is pending again and can be approved.
        $this->app['auth']->forgetGuards();
        $this->bearer($this->applicant)->getJson('/api/v1/reseller-applications/current')->assertJsonPath('data.review_note', 'أرفق إثبات الهوية');
        $this->bearer($this->applicant)->patchJson('/api/v1/reseller-applications/current', ['city' => 'عدن'])->assertOk()->assertJsonPath('data.status', 'pending');

        $this->admin()->decide($id, 'approve')->assertOk();
    }

    public function test_only_pending_applications_are_decided(): void
    {
        $id = $this->apply();
        $this->admin()->decide($id, 'approve')->assertOk();

        $this->decide($id, 'reject', 'x')->assertConflict();
        $this->decide($id, 'approve')->assertConflict();
        $this->assertSame(1, ResellerProfile::query()->where('user_id', $this->applicant->id)->count());
    }

    public function test_admin_can_allow_reapply_before_the_waiting_period(): void
    {
        $id = $this->apply();
        $this->admin()->decide($id, 'reject', 'ناقص')->assertOk();

        $this->postJson("/api/v1/admin/reseller-applications/{$id}/allow-reapply", [], self::ORIGIN)->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'reseller_applications.reapply_allowed']);

        $this->apply(); // a new application is accepted now
        $this->assertSame(2, ResellerApplication::query()->where('user_id', $this->applicant->id)->count());
    }

    public function test_list_filters_and_details_with_history(): void
    {
        $first = $this->apply();
        $this->admin()->decide($first, 'reject', 'ناقص')->assertOk();
        $this->postJson("/api/v1/admin/reseller-applications/{$first}/allow-reapply", [], self::ORIGIN)->assertOk();
        $second = $this->apply(['city' => 'عدن']);

        $this->admin()->getJson('/api/v1/admin/reseller-applications?status=pending', self::ORIGIN)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second);
        $this->getJson('/api/v1/admin/reseller-applications?q=عدن', self::ORIGIN)->assertJsonCount(1, 'data');

        $this->getJson("/api/v1/admin/reseller-applications/{$second}", self::ORIGIN)->assertOk()
            ->assertJsonPath('data.previous_applications.0.id', $first)
            ->assertJsonPath('data.previous_applications.0.review_note', 'ناقص');
    }

    public function test_id_proof_is_reachable_only_through_a_short_signed_link(): void
    {
        $id = $this->apply(['id_proof' => UploadedFile::fake()->image('id.jpg', 600, 400)]);
        $application = ResellerApplication::query()->where('public_id', $id)->firstOrFail();
        $path = $application->idProofFile?->path;
        $this->assertNotNull($path);

        $link = $this->admin()->getJson("/api/v1/admin/reseller-applications/{$id}/id-proof", self::ORIGIN)->assertOk()->json('data.url');
        $this->assertStringContainsString('signature=', $link);
        $this->assertStringContainsString('expires=', $link);
        $this->assertDatabaseHas('audit_logs', ['action' => 'reseller_applications.id_proof_viewed']);

        // The signed link serves the file; the same path without a valid signature does not.
        $this->get($link)->assertOk();
        $unsigned = strtok($link, '?');
        $this->get((string) $unsigned)->assertForbidden();
        $this->get($link.'x')->assertForbidden();
        // Never on the public disk.
        $this->assertFileDoesNotExist(storage_path('app/public/'.$path));
    }

    public function test_review_needs_the_permission(): void
    {
        $id = $this->apply();

        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $this->getJson('/api/v1/admin/reseller-applications', self::ORIGIN)->assertForbidden();
        $this->decide($id, 'approve')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->bearer($this->applicant)->postJson("/api/v1/admin/reseller-applications/{$id}/decision", ['decision' => 'approve'])->assertForbidden();
        $this->assertSame(Status::Pending, ResellerApplication::query()->where('public_id', $id)->value('status'));
    }
}
