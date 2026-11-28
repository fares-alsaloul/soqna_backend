<?php

namespace Tests\Feature\Resellers;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Modules\Auth\Services\PermissionService;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Resellers\Events\ResellerReactivated;
use Modules\Resellers\Events\ResellerSuspended;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Resellers\Services\ResellerEligibility;
use Tests\Feature\Auth\AuthTestCase;

/** P11 batch 3: marketer profile, prompt test 3 (completion), suspension and reactivation, no store routes. */
class ResellerProfileAndSuspensionTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private function marketer(string $name = 'مسوّق'): User
    {
        $user = $this->userWithRoles(['customer', 'reseller'], ['name' => $name]);
        $application = ResellerApplication::factory()->create(['user_id' => $user->id, 'status' => ResellerApplicationStatus::Approved, 'city' => 'صنعاء']);
        ResellerProfile::factory()->create(['user_id' => $user->id, 'application_id' => $application->id, 'status' => ResellerProfileStatus::Active]);

        return $user;
    }

    private function manager(): static
    {
        return $this->actingAsStaff($this->userWithRoles(['system_admin']));
    }

    public function test_marketer_sees_only_their_own_profile(): void
    {
        $a = $this->marketer('المسوّق أ');
        $b = $this->marketer('المسوّق ب');

        $this->bearer($a)->getJson('/api/v1/reseller/profile')->assertOk()
            ->assertJsonPath('data.id', $a->public_id)
            ->assertJsonPath('data.name', 'المسوّق أ')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonMissingPath('data.store_name');

        // There is no way to address another marketer's profile or application from the app.
        $this->bearer($a)->getJson("/api/v1/reseller/profile?id={$b->public_id}")->assertJsonPath('data.id', $a->public_id);
        $this->bearer($a)->getJson('/api/v1/reseller-applications/current')->assertJsonPath('data.full_name', fn ($n) => $n !== null);
        $this->assertNotSame(
            ResellerApplication::query()->where('user_id', $b->id)->value('public_id'),
            $this->bearer($a)->getJson('/api/v1/reseller-applications/current')->json('data.id'),
        );
    }

    public function test_customer_gets_403_from_marketer_routes(): void
    {
        $this->bearer($this->customer())->getJson('/api/v1/reseller/profile')->assertForbidden()->assertJsonPath('code', 'RESELLER_NOT_ELIGIBLE');

        $this->app['auth']->forgetGuards();
        $this->withoutToken()->getJson('/api/v1/reseller/profile')->assertUnauthorized();
    }

    public function test_suspension_blocks_the_marketer_area_and_keeps_everything(): void
    {
        Event::fake([ResellerSuspended::class, ResellerReactivated::class]);
        $marketer = $this->marketer();

        $this->manager()->postJson("/api/v1/admin/resellers/{$marketer->public_id}/suspend", [], self::ORIGIN)
            ->assertUnprocessable()->assertJsonValidationErrors('reason', 'errors');
        $this->postJson("/api/v1/admin/resellers/{$marketer->public_id}/suspend", ['reason' => 'مخالفة سياسة التسويق'], self::ORIGIN)
            ->assertOk()->assertJsonPath('data.status', 'suspended')->assertJsonPath('data.suspension_reason', 'مخالفة سياسة التسويق');
        $this->postJson("/api/v1/admin/resellers/{$marketer->public_id}/suspend", ['reason' => 'x'], self::ORIGIN)->assertConflict();

        Event::assertDispatched(ResellerSuspended::class);
        $this->assertFalse(app(ResellerEligibility::class)->isActive($marketer->refresh()));

        $this->app['auth']->forgetGuards();
        $this->bearer($marketer)->getJson('/api/v1/reseller/profile')->assertForbidden();
        // Still a customer: shopping and favorites work (D-07).
        $this->bearer($marketer)->getJson('/api/v1/products')->assertOk();
        $this->bearer($marketer)->getJson('/api/v1/me/favorites')->assertOk();

        // Nothing deleted: profile, application and role stay.
        $this->assertTrue(ResellerProfile::query()->where('user_id', $marketer->id)->exists());
        $this->assertTrue(ResellerApplication::query()->where('user_id', $marketer->id)->exists());
        app(PermissionService::class)->flush();
        $this->assertContains('reseller', app(PermissionService::class)->rolesFor($marketer));
        $this->assertDatabaseHas('audit_logs', ['action' => 'resellers.suspended']);
    }

    public function test_reactivation_restores_access(): void
    {
        Event::fake([ResellerReactivated::class]);
        $marketer = $this->marketer();

        $this->manager()->postJson("/api/v1/admin/resellers/{$marketer->public_id}/reactivate", [], self::ORIGIN)->assertConflict();
        $this->postJson("/api/v1/admin/resellers/{$marketer->public_id}/suspend", ['reason' => 'مراجعة'], self::ORIGIN)->assertOk();
        $this->postJson("/api/v1/admin/resellers/{$marketer->public_id}/reactivate", [], self::ORIGIN)
            ->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.suspension_reason', null);

        Event::assertDispatched(ResellerReactivated::class);
        $this->assertDatabaseHas('audit_logs', ['action' => 'resellers.reactivated']);

        $this->app['auth']->forgetGuards();
        $this->bearer($marketer)->getJson('/api/v1/reseller/profile')->assertOk();
    }

    public function test_admin_lists_and_filters_marketers(): void
    {
        $this->marketer('أحمد');
        $suspended = $this->marketer('خالد');

        $this->manager()->postJson("/api/v1/admin/resellers/{$suspended->public_id}/suspend", ['reason' => 'x'], self::ORIGIN)->assertOk();

        $this->getJson('/api/v1/admin/resellers', self::ORIGIN)->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/admin/resellers?status=suspended', self::ORIGIN)->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'خالد');
        $this->getJson('/api/v1/admin/resellers?q=أحمد', self::ORIGIN)->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/resellers/{$suspended->public_id}", self::ORIGIN)->assertOk()->assertJsonPath('data.city', 'صنعاء');
        $this->getJson('/api/v1/admin/resellers/01JUNKJUNKJUNKJUNKJUNKJUNK', self::ORIGIN)->assertNotFound();
    }

    public function test_finance_staff_views_but_cannot_suspend(): void
    {
        $marketer = $this->marketer();

        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $this->getJson('/api/v1/admin/resellers', self::ORIGIN)->assertOk();
        $this->postJson("/api/v1/admin/resellers/{$marketer->public_id}/suspend", ['reason' => 'x'], self::ORIGIN)->assertForbidden();

        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->getJson('/api/v1/admin/resellers', self::ORIGIN)->assertForbidden();
    }

    public function test_no_marketer_store_product_or_pricing_routes_exist(): void
    {
        Artisan::call('route:list', ['--json' => true]);
        $routes = collect(json_decode(Artisan::output(), true))->pluck('uri');

        $marketerRoutes = $routes->filter(fn (string $uri) => str_contains($uri, 'reseller'));
        $this->assertNotEmpty($marketerRoutes);

        // Compare whole path segments ("reseller" itself contains "sell").
        $forbidden = ['store', 'stores', 'shop', 'shops', 'product', 'products', 'price', 'prices', 'pricing', 'catalog', 'orders', 'sales', 'inventory'];
        foreach ($marketerRoutes as $uri) {
            $segments = array_map('strtolower', explode('/', (string) $uri));
            $this->assertSame([], array_values(array_intersect($segments, $forbidden)), "Forbidden marketer route: {$uri}");
        }
        $this->assertSame([], $routes->filter(fn (string $uri) => preg_match('/reseller-store|reseller\/(products|prices|store)/', $uri) === 1)->values()->all());
    }
}
