<?php

namespace Tests\Feature\Reviews;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Reviews\Models\ProductReview;
use Modules\Reviews\Models\ReviewReport;
use Tests\Feature\Commissions\CommissionTestCase;

/** P19 batch 2: reports and moderation (D-51, D-136). */
class ModerationTest extends CommissionTestCase
{
    private int $reviewId;

    protected function setUp(): void
    {
        parent::setUp();
        $order = $this->collect($this->order([$this->pot->id => 1]));
        $item = (int) DB::table('order_items')->where('order_id', $order->id)->value('id');
        $this->reviewId = (int) $this->bearer($this->customer)->postJson("/api/v1/order-items/{$item}/review", ['rating' => 1, 'comment' => 'سيء'])->assertCreated()->json('data.id');
        $this->app['auth']->forgetGuards();
    }

    private function report(User $by, string $reason = 'تقييم مسيء'): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->bearer($by)->postJson("/api/v1/reviews/{$this->reviewId}/reports", ['reason' => $reason]);
    }

    private function moderator(): void
    {
        $this->actingAsStaff($this->userWithRoles(['customer_service']));
    }

    public function test_anyone_but_the_author_reports_once_with_a_reason(): void
    {
        $other = $this->customer();
        $this->report($other)->assertCreated()->assertJsonPath('data.status', 'open');
        $this->report($other)->assertConflict(); // once per user
        $this->report($this->customer)->assertConflict(); // not one's own review
        $this->report($this->marketer)->assertCreated();
        $this->report($this->customer(), '<b></b>')->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->postJson("/api/v1/reviews/{$this->reviewId}/reports", ['reason' => 'x'])->assertUnauthorized();

        $this->assertSame(2, ReviewReport::query()->count());
        $this->assertSame('visible', ProductReview::query()->value('status')?->value, 'no automatic hiding by number of reports');
    }

    public function test_dismissing_keeps_the_review_and_hiding_closes_every_open_report(): void
    {
        $first = (int) $this->report($this->customer())->json('data.id');
        $second = (int) $this->report($this->customer())->json('data.id');
        $third = (int) $this->report($this->customer())->json('data.id');
        $this->moderator();

        $this->getJson('/api/v1/admin/review-reports?status=open', self::ORIGIN)->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.review.comment', 'سيء')->assertJsonPath('data.0.review.product.slug', $this->pot->slug);

        $this->postJson("/api/v1/admin/review-reports/{$first}/resolve", ['decision' => 'dismiss'], self::ORIGIN)->assertOk()->assertJsonPath('data.status', 'dismissed');
        $this->assertSame('visible', ProductReview::query()->value('status')?->value);

        $this->postJson("/api/v1/admin/review-reports/{$second}/resolve", ['decision' => 'hide'], self::ORIGIN)->assertOk()->assertJsonPath('data.status', 'actioned');
        $this->assertSame('hidden', ProductReview::query()->value('status')?->value);
        $this->assertSame('actioned', ReviewReport::query()->findOrFail($third)->status->value, 'all open reports closed');
        $this->postJson("/api/v1/admin/review-reports/{$first}/resolve", ['decision' => 'hide'], self::ORIGIN)->assertConflict();
        $this->assertDatabaseHas('audit_logs', ['action' => 'reviews.report_actioned']);

        // The hidden review leaves the list and the rating at once (D-133).
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/products/{$this->pot->slug}/reviews")->assertJsonCount(0, 'data')->assertJsonPath('meta.rating.count', 0);
        $this->getJson("/api/v1/products/{$this->pot->slug}")->assertJsonPath('data.rating', ['average' => null, 'count' => 0]);
        $this->report($this->customer())->assertNotFound(); // a hidden review cannot be reported
    }

    public function test_a_moderator_hides_directly_and_only_moderators_moderate(): void
    {
        $this->moderator();
        $this->postJson("/api/v1/admin/reviews/{$this->reviewId}/hide", ['reason' => 'محتوى غير لائق'], self::ORIGIN)->assertOk()->assertJsonPath('data.status', 'hidden');
        $this->assertDatabaseHas('audit_logs', ['action' => 'reviews.hidden']);

        // The author editing a hidden review does not bring it back.
        $item = (int) ProductReview::query()->value('order_item_id');
        $this->app['auth']->forgetGuards();
        $this->bearer($this->customer)->postJson("/api/v1/order-items/{$item}/review", ['rating' => 5, 'comment' => 'تعديل'])->assertOk();
        $this->assertSame('hidden', ProductReview::query()->value('status')?->value);

        foreach (['finance_staff', 'warehouse_staff', 'orders_officer'] as $role) {
            $this->actingAsStaff($this->userWithRoles([$role]));
            $this->getJson('/api/v1/admin/review-reports', self::ORIGIN)->assertForbidden();
            $this->postJson("/api/v1/admin/reviews/{$this->reviewId}/hide", [], self::ORIGIN)->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->bearer($this->marketer)->getJson('/api/v1/admin/review-reports')->assertForbidden();
    }
}
