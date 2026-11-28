<?php

namespace Tests\Feature\SpecialRequests;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\SpecialRequests\Models\SpecialRequest;
use Tests\Feature\Auth\AuthTestCase;

/** P19b batch 2: queue, assignment, offer and "unavailable" by the team (FR-116, FR-117, BR-197, D-139, D-141, D-142). */
class SpecialRequestAdminTest extends AuthTestCase
{
    private const ORIGIN = ['Origin' => 'http://localhost:3000'];

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local', ['serve' => true]);
        $this->customer = $this->customer(['preferred_currency' => 'SAR', 'name' => 'منى']);
    }

    private function submit(): string
    {
        return $this->bearer($this->customer)->post('/api/v1/special-requests', [
            'description' => 'مكواة بخار',
            'images' => [UploadedFile::fake()->image('a.jpg', 200, 200)],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    /** @param  array<string, mixed>  $body */
    private function as(User $staff, string $method, string $uri, array $body = []): TestResponse
    {
        $this->actingAsStaff($staff);

        return $this->json($method, '/api/v1/admin/special-requests'.$uri, $body, self::ORIGIN);
    }

    public function test_only_special_requests_manage_sees_the_queue_and_images(): void
    {
        $id = $this->submit();
        foreach (['finance_staff', 'orders_manager'] as $role) {
            $this->as($this->userWithRoles([$role]), 'GET', '')->assertForbidden();
            $this->as($this->userWithRoles([$role]), 'GET', "/{$id}")->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->bearer($this->userWithRoles(['reseller']))->getJson('/api/v1/admin/special-requests')->assertForbidden();
        $this->bearer($this->userWithRoles(['reseller']))->getJson("/api/v1/special-requests/{$id}")->assertNotFound();

        foreach (['store_admin', 'customer_service', 'products_manager'] as $role) {
            $this->as($this->userWithRoles([$role]), 'GET', '')->assertOk()->assertJsonPath('data.0.id', $id)
                ->assertJsonPath('data.0.customer.name', 'منى')->assertJsonPath('data.0.description', 'مكواة بخار');
        }

        $staff = $this->userWithRoles(['customer_service']);
        $imageId = $this->as($staff, 'GET', "/{$id}")->assertOk()->assertJsonCount(1, 'data.images')->json('data.images.0.id');
        $this->as($staff, 'GET', "/{$id}/images/{$imageId}")->assertOk()->assertJsonStructure(['data' => ['url', 'mime_type', 'expires_at']]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'special_requests.image_viewed', 'actor_id' => $staff->id]);

        // An image of another request is 404.
        $this->customer = $this->customer();
        $other = $this->submit();
        $this->as($staff, 'GET', "/{$other}/images/{$imageId}")->assertNotFound();
    }

    public function test_assign_moves_to_review_and_filters_work(): void
    {
        $id = $this->submit();
        $agent = $this->userWithRoles(['customer_service']);
        $lead = $this->userWithRoles(['store_admin']);

        $this->as($lead, 'POST', "/{$id}/assign", ['assignee_id' => $this->customer->id])->assertUnprocessable()->assertJsonValidationErrors('assignee_id');
        $this->as($lead, 'POST', "/{$id}/assign", ['assignee_id' => $this->userWithRoles(['finance_staff'])->id])->assertUnprocessable();

        $this->as($lead, 'POST', "/{$id}/assign", ['assignee_id' => $agent->id])->assertOk()
            ->assertJsonPath('data.status', 'in_review')->assertJsonPath('data.assigned_to.id', $agent->id)
            ->assertJsonPath('data.history.1.from', 'submitted')->assertJsonPath('data.history.1.to', 'in_review');
        $this->assertDatabaseHas('audit_logs', ['action' => 'special_requests.assigned', 'actor_id' => $lead->id]);

        // Reassigning keeps the status and adds no history row.
        $manager = $this->userWithRoles(['products_manager']);
        $this->as($lead, 'POST', "/{$id}/assign", ['assignee_id' => $manager->id])->assertOk()->assertJsonPath('data.status', 'in_review')->assertJsonCount(2, 'data.history');

        $unassigned = $this->submit();
        $this->as($manager, 'GET', '?assigned=me')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->as($manager, 'GET', '?assigned=unassigned')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $unassigned);
        $this->as($manager, 'GET', '?status=in_review')->assertJsonCount(1, 'data');
        $this->as($manager, 'GET', '?status=nope')->assertUnprocessable();

        // A closed request cannot be assigned.
        $this->bearer($this->customer)->postJson("/api/v1/special-requests/{$unassigned}/cancel")->assertOk();
        $this->as($lead, 'POST', "/{$unassigned}/assign", ['assignee_id' => $agent->id])->assertStatus(409);
    }

    public function test_assign_accepts_the_staff_public_id_the_panel_knows(): void
    {
        $id = $this->submit();
        $agent = $this->userWithRoles(['customer_service']);

        // The panel only knows public ids (from /admin/me and /admin/staff).
        $this->as($agent, 'POST', "/{$id}/assign", ['assignee_id' => $agent->public_id])->assertOk()
            ->assertJsonPath('data.status', 'in_review')->assertJsonPath('data.assigned_to.name', $agent->name);
        $this->as($agent, 'POST', "/{$id}/offers", ['price' => 100, 'availability_days' => 5])->assertCreated();

        // An unknown or malformed id is a field error, and a customer's public id is refused as before.
        $this->as($agent, 'POST', "/{$id}/assign", ['assignee_id' => '01AAAAAAAAAAAAAAAAAAAAAAAA'])->assertUnprocessable()->assertJsonValidationErrors('assignee_id');
        $this->as($agent, 'POST', "/{$id}/assign", ['assignee_id' => 'not-an-id'])->assertUnprocessable()->assertJsonValidationErrors('assignee_id');
        $this->as($agent, 'POST', "/{$id}/assign", ['assignee_id' => $this->customer->public_id])->assertUnprocessable()->assertJsonValidationErrors('assignee_id');
    }

    public function test_the_assignee_sends_an_offer_in_the_customer_currency_and_the_customer_is_notified(): void
    {
        $id = $this->submit();
        $agent = $this->userWithRoles(['customer_service']);
        $this->as($agent, 'POST', "/{$id}/offers", ['price' => 100, 'availability_days' => 5])->assertStatus(409); // not in review yet
        $this->as($agent, 'POST', "/{$id}/assign", ['assignee_id' => $agent->id])->assertOk();

        $this->as($this->userWithRoles(['store_admin']), 'POST', "/{$id}/offers", ['price' => 100, 'availability_days' => 5])->assertForbidden(); // not the assignee
        $this->as($agent, 'POST', "/{$id}/offers", ['price' => 0, 'availability_days' => 5])->assertUnprocessable()->assertJsonValidationErrors('price');
        $this->as($agent, 'POST', "/{$id}/offers", ['price' => 10, 'availability_days' => 5, 'currency' => 'EUR'])->assertUnprocessable()->assertJsonValidationErrors('currency');

        $this->freezeSecond();
        $this->as($agent, 'POST', "/{$id}/offers", ['price' => '149.999', 'availability_days' => 7])->assertCreated()
            ->assertJsonPath('data.status', 'offered')->assertJsonPath('data.offers.0.currency', 'SAR')
            ->assertJsonPath('data.offers.0.price', '150.00')->assertJsonPath('data.offers.0.status', 'sent')
            ->assertJsonPath('data.offers.0.response_deadline_at', now()->addDays(3)->toIso8601String()); // D-139 default setting
        $this->assertDatabaseHas('special_request_status_history', ['to_status' => 'offered', 'from_status' => 'in_review', 'actor_id' => $agent->id]);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->customer->id, 'type' => 'special_request_offered']);
        $this->as($agent, 'POST', "/{$id}/offers", ['price' => 1, 'availability_days' => 1])->assertStatus(409); // one offer

        $this->app['auth']->forgetGuards();
        $this->bearer($this->customer)->getJson("/api/v1/special-requests/{$id}", ['Accept-Language' => 'ar'])->assertOk()
            ->assertJsonPath('data.offer.price', '150.00')->assertJsonPath('data.offer.currency', 'SAR')->assertJsonPath('data.offer.availability_days', 7)
            ->assertJsonMissingPath('data.assigned_to')->assertJsonMissingPath('data.offer.created_by');
        $this->bearer($this->customer)->getJson('/api/v1/notifications', ['Accept-Language' => 'ar'])->assertOk()
            ->assertJsonPath('data.0.body', 'عرض لطلبك الخاص: 150.00 SAR، ويتوفر خلال 7 يوم. افتح الطلب لقبوله أو رفضه.');

        // A staff-chosen response period and another active currency.
        $second = $this->submit();
        $this->as($agent, 'POST', "/{$second}/assign", ['assignee_id' => $agent->id]);
        $this->as($agent, 'POST', "/{$second}/offers", ['price' => 25000, 'currency' => 'YER', 'availability_days' => 2, 'response_days' => 10])->assertCreated()
            ->assertJsonPath('data.offers.0.price', '25000.00')->assertJsonPath('data.offers.0.response_deadline_at', now()->addDays(10)->toIso8601String());
    }

    public function test_unavailable_needs_a_note_and_notifies_the_customer(): void
    {
        $id = $this->submit();
        $agent = $this->userWithRoles(['products_manager']);
        $this->as($agent, 'POST', "/{$id}/assign", ['assignee_id' => $agent->id])->assertOk();

        $this->as($agent, 'POST', "/{$id}/status", ['status' => 'unavailable'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->as($agent, 'POST', "/{$id}/status", ['status' => 'cancelled', 'note' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->as($agent, 'POST', "/{$id}/status", ['status' => 'unavailable', 'note' => 'غير متوفر لدى <b>الموردين</b>'])->assertOk()
            ->assertJsonPath('data.status', 'unavailable')->assertJsonPath('data.history.2.note', 'غير متوفر لدى الموردين');
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->customer->id, 'type' => 'special_request_unavailable']);
        $this->as($agent, 'POST', "/{$id}/status", ['status' => 'unavailable', 'note' => 'مرة أخرى'])->assertStatus(409);

        $this->app['auth']->forgetGuards();
        $this->bearer($this->customer)->getJson("/api/v1/special-requests/{$id}")->assertJsonPath('data.unavailable_note', 'غير متوفر لدى الموردين');
    }

    public function test_no_stock_money_or_commission_changes(): void
    {
        $tables = ['stock_reservations', 'stock_movements', 'commissions', 'reseller_wallet_transactions', 'orders', 'payments', 'referral_attributions'];
        $counts = fn (): array => collect($tables)->filter(fn (string $t) => Schema::hasTable($t))
            ->mapWithKeys(fn (string $t) => [$t => DB::table($t)->count()])->all();
        $before = $counts();

        $id = $this->submit();
        $agent = $this->userWithRoles(['customer_service']);
        $this->as($agent, 'POST', "/{$id}/assign", ['assignee_id' => $agent->id]);
        $this->as($agent, 'POST', "/{$id}/offers", ['price' => 10, 'availability_days' => 1])->assertCreated();

        $this->assertSame($before, $counts());
        $this->assertNotEmpty($before);
        $this->assertSame(1, SpecialRequest::query()->count());
    }
}
