<?php

namespace Tests\Feature\SpecialRequests;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Catalog\Enums\ProductStatus;
use Modules\Catalog\Models\Product;
use Modules\SpecialRequests\Models\SpecialRequest;
use Tests\Feature\Commissions\CommissionTestCase;

/** P19b batch 3: reply to the offer, expiry, linking the catalog product, and buying it as a normal order (BR-196, BR-203, BR-205, D-139, D-141). */
class SpecialRequestLifecycleTest extends CommissionTestCase
{
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = $this->userWithRoles(['products_manager']);
    }

    /** @param  array<string, mixed>  $body */
    private function staff(string $method, string $uri, array $body = []): TestResponse
    {
        $this->actingAsStaff($this->agent);

        return $this->json($method, '/api/v1/admin/special-requests'.$uri, $body, self::ORIGIN);
    }

    private function customerCall(string $uri): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->bearer($this->customer)->postJson('/api/v1/special-requests'.$uri);
    }

    /** A request in "offered" with a 3-day deadline. */
    private function offered(string $description = 'طنجرة ضغط 10 لتر'): string
    {
        $this->app['auth']->forgetGuards();
        $id = $this->bearer($this->customer)->postJson('/api/v1/special-requests', ['description' => $description])->assertCreated()->json('data.id');
        $this->staff('POST', "/{$id}/assign", ['assignee_id' => $this->agent->id])->assertOk();
        $this->staff('POST', "/{$id}/offers", ['price' => 12000, 'availability_days' => 4])->assertCreated();

        return $id;
    }

    public function test_full_cycle_ends_in_a_normal_order_at_the_catalog_price_without_commission(): void
    {
        $id = $this->offered();
        $this->staff('POST', "/{$id}/status", ['status' => 'fulfilled', 'product_id' => $this->pot->public_id])->assertStatus(409); // not accepted yet

        $this->customerCall("/{$id}/offer/accept")->assertOk()->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.offer.status', 'accepted');
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->agent->id, 'type' => 'special_request_accepted']);
        $this->customerCall("/{$id}/offer/decline")->assertStatus(409); // already answered

        // The product must be an existing active catalog product.
        $draft = Product::factory()->create(['status' => ProductStatus::Draft]);
        $this->staff('POST', "/{$id}/status", ['status' => 'fulfilled', 'product_id' => $draft->public_id])->assertUnprocessable()->assertJsonValidationErrors('product_id');
        $this->staff('POST', "/{$id}/status", ['status' => 'fulfilled'])->assertUnprocessable()->assertJsonValidationErrors('product_id');

        $this->staff('POST', "/{$id}/status", ['status' => 'fulfilled', 'product_id' => $this->pot->public_id])->assertOk()
            ->assertJsonPath('data.status', 'fulfilled')->assertJsonPath('data.product.slug', $this->pot->slug);
        $this->assertDatabaseHas('audit_logs', ['action' => 'special_requests.fulfilled', 'actor_id' => $this->agent->id]);
        $notice = DB::table('user_notifications')->where('user_id', $this->customer->id)->where('type', 'special_request_fulfilled')->first();
        $this->assertNotNull($notice);
        $this->assertEquals(['screen' => 'product', 'slug' => $this->pot->slug], json_decode($notice->data, true)['link']);

        $this->app['auth']->forgetGuards();
        $this->bearer($this->customer)->getJson("/api/v1/special-requests/{$id}")->assertJsonPath('data.product.slug', $this->pot->slug)
            ->assertJsonPath('data.history.*.status', ['submitted', 'in_review', 'offered', 'accepted', 'fulfilled']);

        // Buying it: a normal order at the unified catalog price (10000), not the offer price (12000), with no commission (no link).
        $order = $this->order([$this->pot->id => 1], viaLinks: false);
        $this->assertSame('10000.00', (string) DB::table('order_items')->where('order_id', $order->id)->value('unit_price'));
        $this->collect($order);
        $this->assertCount(0, $this->commissions($order));
    }

    public function test_decline_and_the_expiry_job(): void
    {
        $declined = $this->offered();
        $this->customerCall("/{$declined}/offer/decline")->assertOk()->assertJsonPath('data.status', 'declined');
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->agent->id, 'type' => 'special_request_declined']);
        $this->customerCall("/{$declined}/offer/accept")->assertStatus(409);

        $expiring = $this->offered('مروحة سقف');
        $this->travel(2)->days();
        $this->artisan('special-requests:expire-offers')->expectsOutput('Expired special request offers: 0')->assertSuccessful();
        $this->travel(1)->days();
        $this->travel(1)->minutes();
        $this->artisan('special-requests:expire-offers')->expectsOutput('Expired special request offers: 1')->assertSuccessful();
        $this->artisan('special-requests:expire-offers')->expectsOutput('Expired special request offers: 0')->assertSuccessful();

        $request = SpecialRequest::query()->where('public_id', $expiring)->firstOrFail();
        $this->assertSame('expired', $request->status->value);
        $this->assertDatabaseHas('special_request_offers', ['special_request_id' => $request->id, 'status' => 'expired']);
        $this->assertDatabaseHas('special_request_status_history', ['special_request_id' => $request->id, 'from_status' => 'offered', 'to_status' => 'expired', 'actor_id' => null]);
        $this->assertSame('declined', SpecialRequest::query()->where('public_id', $declined)->firstOrFail()->status->value, 'answered offers are untouched');
    }

    public function test_accepting_after_the_deadline_expires_the_offer_even_before_the_job(): void
    {
        $id = $this->offered();
        $this->travel(3)->days();
        $this->travel(1)->minutes();

        $this->customerCall("/{$id}/offer/accept")->assertStatus(409)->assertJsonPath('code', 'SPECIAL_REQUEST_OFFER_EXPIRED');
        $this->assertSame('expired', SpecialRequest::query()->where('public_id', $id)->firstOrFail()->status->value);
        $this->assertDatabaseMissing('user_notifications', ['type' => 'special_request_accepted']);
    }

    public function test_the_expiry_job_is_scheduled_hourly(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('special-requests:expire-offers')->assertSuccessful();
    }

    public function test_no_stock_or_commission_at_any_status(): void
    {
        $reserved = fn (): int => (int) DB::table('stock_reservations')->count();
        $before = [$reserved(), DB::table('commissions')->count(), DB::table('reseller_wallet_transactions')->count(), DB::table('orders')->count()];

        $id = $this->offered();
        $this->customerCall("/{$id}/offer/accept")->assertOk();
        $this->staff('POST', "/{$id}/status", ['status' => 'fulfilled', 'product_id' => $this->pot->public_id])->assertOk();

        $this->assertSame($before, [$reserved(), DB::table('commissions')->count(), DB::table('reseller_wallet_transactions')->count(), DB::table('orders')->count()]);
        $this->assertSame(50, (int) DB::table('product_stock')->where('product_id', $this->pot->id)->sum('quantity_on_hand'));
    }
}
