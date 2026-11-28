<?php

namespace Tests\Feature\SpecialRequests;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\SpecialRequests\Models\SpecialRequest;
use Tests\Feature\Auth\AuthTestCase;

/** P19b batch 1: the customer submits, lists, reads and cancels own special requests (FR-114, FR-115, BR-197, BR-204, D-138, D-140). */
class SpecialRequestSubmitTest extends AuthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_a_guest_cannot_submit(): void
    {
        $this->postJson('/api/v1/special-requests', ['description' => 'خلاط'])->assertUnauthorized();
        $this->assertSame(0, SpecialRequest::query()->count());
    }

    public function test_a_customer_submits_images_and_a_description_privately(): void
    {
        $user = $this->customer();
        $response = $this->bearer($user)->post('/api/v1/special-requests', [
            'description' => 'خلاط كهربائي بثلاث سرعات',
            'images' => [UploadedFile::fake()->image('a.jpg', 300, 300), UploadedFile::fake()->image('b.png', 300, 300)],
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.images_count', 2)
            ->assertJsonPath('data.description', 'خلاط كهربائي بثلاث سرعات')->assertJsonPath('data.offer', null)
            ->assertJsonPath('data.history.0.status', 'submitted')
            ->assertJsonMissingPath('data.assigned_to')->assertJsonMissingPath('data.user_id');

        $request = SpecialRequest::query()->where('public_id', $response->json('data.id'))->firstOrFail();
        $files = DB::table('private_files')->whereIn('id', DB::table('special_request_images')->where('special_request_id', $request->id)->pluck('file_id'))->get();
        $this->assertCount(2, $files);
        foreach ($files as $file) {
            $this->assertSame('special_request_image', $file->purpose);
            $this->assertSame('local', $file->disk, 'private disk, never public');
            Storage::disk('local')->assertExists($file->path);
        }
        $this->assertDatabaseHas('special_request_status_history', ['special_request_id' => $request->id, 'from_status' => null, 'to_status' => 'submitted', 'actor_id' => $user->id]);

        // Image only, or description only, are both enough.
        $this->bearer($user)->post('/api/v1/special-requests', ['images' => [UploadedFile::fake()->image('c.webp', 100, 100)]], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.description', null);
        $this->bearer($user)->postJson('/api/v1/special-requests', ['description' => 'مكنسة'])->assertCreated()->assertJsonPath('data.images_count', 0);
    }

    public function test_input_is_validated(): void
    {
        $user = $this->customer();
        $this->bearer($user)->postJson('/api/v1/special-requests', [])->assertUnprocessable()->assertJsonValidationErrors(['description', 'images']);
        $this->bearer($user)->postJson('/api/v1/special-requests', ['description' => str_repeat('a', 2001)])->assertUnprocessable()->assertJsonValidationErrors('description');

        $six = array_map(fn (int $i) => UploadedFile::fake()->image("{$i}.jpg", 50, 50), range(1, 6));
        $this->bearer($user)->post('/api/v1/special-requests', ['images' => $six], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('images');

        $big = UploadedFile::fake()->image('big.jpg')->size(5121);
        $this->bearer($user)->post('/api/v1/special-requests', ['images' => [$big]], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('images.0');

        // A PDF renamed to .jpg is rejected by its bytes.
        $fake = UploadedFile::fake()->createWithContent('photo.jpg', "%PDF-1.4\n%fake\n");
        $this->bearer($user)->post('/api/v1/special-requests', ['images' => [$fake]], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('images.0');

        $this->assertSame(0, SpecialRequest::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_open_limit_counts_submitted_in_review_and_offered(): void
    {
        $user = $this->customer();
        foreach (['submitted', 'in_review', 'offered'] as $status) {
            SpecialRequest::factory()->create(['user_id' => $user->id])->forceFill(['status' => $status])->save();
        }
        $this->bearer($user)->postJson('/api/v1/special-requests', ['description' => 'فرن'], ['Accept-Language' => 'ar'])
            ->assertStatus(409)->assertJsonPath('code', 'SPECIAL_REQUEST_LIMIT_REACHED');

        // Closed requests do not count; another customer has their own limit.
        SpecialRequest::query()->where('status', 'offered')->update(['status' => 'declined']);
        $this->bearer($user)->postJson('/api/v1/special-requests', ['description' => 'فرن'])->assertCreated();
        $this->bearer($this->customer())->postJson('/api/v1/special-requests', ['description' => 'فرن'])->assertCreated();

        // The limit is a setting (D-138).
        DB::table('store_settings')->where('setting_key', 'special_requests.max_open_per_user')->update(['value' => json_encode(5)]);
        $this->bearer($user)->postJson('/api/v1/special-requests', ['description' => 'غسالة'])->assertCreated();
    }

    public function test_owner_only_list_detail_and_cancel_before_an_offer(): void
    {
        $owner = $this->customer();
        $other = $this->customer();
        $id = $this->bearer($owner)->postJson('/api/v1/special-requests', ['description' => 'ثلاجة صغيرة'])->assertCreated()->json('data.id');

        $this->bearer($other)->getJson("/api/v1/special-requests/{$id}")->assertNotFound();
        $this->bearer($other)->postJson("/api/v1/special-requests/{$id}/cancel")->assertNotFound();
        $this->bearer($other)->getJson('/api/v1/special-requests')->assertOk()->assertJsonCount(0, 'data');

        $this->bearer($owner)->getJson('/api/v1/special-requests')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->bearer($owner)->getJson("/api/v1/special-requests/{$id}")->assertOk()->assertJsonPath('data.status', 'submitted');

        $this->bearer($owner)->postJson("/api/v1/special-requests/{$id}/cancel")->assertOk()
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.history.1.status', 'cancelled');
        $this->bearer($owner)->postJson("/api/v1/special-requests/{$id}/cancel")->assertStatus(409);

        $offered = SpecialRequest::factory()->create(['user_id' => $owner->id]);
        $offered->forceFill(['status' => 'offered'])->save();
        $this->bearer($owner)->postJson("/api/v1/special-requests/{$offered->public_id}/cancel")->assertStatus(409)->assertJsonPath('code', 'CONFLICT_STATE');
    }

    public function test_staff_cannot_use_the_customer_routes(): void
    {
        $this->actingAsStaff($this->userWithRoles(['customer_service']));
        $this->postJson('/api/v1/special-requests', ['description' => 'x'], ['Origin' => 'http://localhost:3000'])->assertForbidden();
    }
}
