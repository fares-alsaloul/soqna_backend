<?php

namespace Tests\Unit\Resellers;

use App\Enums\UserStatus;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Modules\Auth\Models\Role;
use Modules\Auth\Services\PermissionService;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Resellers\Services\ResellerEligibility;
use Tests\TestCase;

/** P11: ResellerEligibility is the single answer to "approved marketer, not suspended, now?" (BR-185, BR-188). */
class ResellerEligibilityTest extends TestCase
{
    use RefreshDatabase;

    private ResellerEligibility $eligibility;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->eligibility = app(ResellerEligibility::class);

        Route::middleware(['api', 'auth:sanctum', 'reseller.active'])->get('/api/v1/_test/marketer-area', fn () => ['ok' => true]);
    }

    /** @param  list<string>  $roles */
    private function user(array $roles, ?ResellerProfileStatus $profile = null): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::query()->whereIn('code', $roles)->pluck('id'));

        if ($profile !== null) {
            $application = ResellerApplication::factory()->create(['user_id' => $user->id, 'status' => ResellerApplicationStatus::Approved]);
            ResellerProfile::factory()->create([
                'user_id' => $user->id,
                'application_id' => $application->id,
                'status' => $profile,
                'suspension_reason' => $profile === ResellerProfileStatus::Suspended ? 'مخالفة موثقة' : null,
            ]);
        }

        app(PermissionService::class)->flush();

        return $user;
    }

    public function test_approved_active_marketer_is_eligible(): void
    {
        $user = $this->user(['customer', 'reseller'], ResellerProfileStatus::Active);

        $this->assertTrue($this->eligibility->isActive($user));
        $this->assertNotNull($this->eligibility->activeProfile($user));
        $this->withToken($user->createToken('t')->plainTextToken)->getJson('/api/v1/_test/marketer-area')->assertOk();
    }

    public function test_suspended_marketer_is_not_eligible_and_gets_403(): void
    {
        $user = $this->user(['customer', 'reseller'], ResellerProfileStatus::Suspended);

        $this->assertFalse($this->eligibility->isActive($user));
        $this->withToken($user->createToken('t')->plainTextToken)->getJson('/api/v1/_test/marketer-area')
            ->assertForbidden()->assertJsonPath('code', 'RESELLER_NOT_ELIGIBLE');
    }

    public function test_customer_without_approval_is_not_eligible(): void
    {
        $customer = $this->user(['customer']);

        $this->assertFalse($this->eligibility->isActive($customer));
        $this->withToken($customer->createToken('t')->plainTextToken)->getJson('/api/v1/_test/marketer-area')->assertForbidden();
    }

    public function test_role_without_profile_or_profile_without_role_is_not_enough(): void
    {
        $this->assertFalse($this->eligibility->isActive($this->user(['customer', 'reseller'])));

        $profileOnly = $this->user(['customer'], ResellerProfileStatus::Active);
        $this->assertFalse($this->eligibility->isActive($profileOnly));
    }

    public function test_suspended_user_account_is_not_eligible(): void
    {
        $user = $this->user(['customer', 'reseller'], ResellerProfileStatus::Active);
        $user->forceFill(['status' => UserStatus::Suspended])->save();

        $this->assertFalse($this->eligibility->isActive($user));
        $this->assertFalse($this->eligibility->isActive(null));
    }
}
