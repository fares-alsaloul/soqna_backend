<?php

namespace Tests\Feature\Reviews;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Catalog\Support\ProductCacheVersion;
use Modules\Orders\Models\Order;
use Modules\Reviews\Models\ProductReview;
use Tests\Feature\Commissions\CommissionTestCase;

/** P19 batch 1: reviews by real buyers only, one per line, plain text, average and count (D-51, D-132 to D-135). */
class ReviewTest extends CommissionTestCase
{
    private function item(Order $order, int $productId): int
    {
        return (int) DB::table('order_items')->where('order_id', $order->id)->where('product_id', $productId)->value('id');
    }

    /** @param  array<string, mixed>  $body */
    private function review(int $itemId, array $body, $as = null): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->bearer($as ?? $this->customer)->postJson("/api/v1/order-items/{$itemId}/review", $body);
    }

    public function test_the_order_details_give_the_line_id_that_the_review_uses(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 1]));
        $this->app['auth']->forgetGuards();
        $lineId = $this->bearer($this->customer)->getJson("/api/v1/orders/{$order->public_id}")->assertOk()
            ->assertJsonPath('data.items.0.id', $this->item($order, $this->pot->id))
            ->json('data.items.0.id');

        $this->review((int) $lineId, ['rating' => 5])->assertCreated();
    }

    public function test_a_buyer_reviews_once_per_line_and_can_edit_it(): void
    {
        $this->customer->forceFill(['name' => 'سارة أحمد علي'])->save();
        $order = $this->collect($this->order([$this->pot->id => 2]));
        $item = $this->item($order, $this->pot->id);

        $this->review($item, ['rating' => 4, 'comment' => 'جيد'])->assertCreated()
            ->assertJsonPath('data.rating', 4)->assertJsonPath('data.reviewer', 'سارة')->assertJsonPath('data.edited', false);
        $this->travel(1)->minutes();
        $this->review($item, ['rating' => 2, 'comment' => 'تغيّر رأيي'])->assertOk()->assertJsonPath('data.rating', 2)->assertJsonPath('data.edited', true);
        $this->assertSame(1, ProductReview::query()->count(), 'one review per line');

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/products/{$this->pot->slug}/reviews")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.comment', 'تغيّر رأيي')->assertJsonPath('data.0.reviewer', 'سارة')
            ->assertJsonPath('meta.rating', ['average' => '2.0', 'count' => 1])
            ->assertJsonMissingPath('data.0.user_id');
        $this->getJson("/api/v1/products/{$this->pot->slug}")->assertOk()->assertJsonPath('data.rating', ['average' => '2.0', 'count' => 1]);
    }

    public function test_the_average_counts_visible_reviews_only(): void
    {
        $other = $this->customer(['preferred_currency' => 'YER']);
        $a = $this->collect($this->order([$this->pot->id => 1]));
        $b = $this->collect($this->order([$this->pot->id => 1], buyer: $other));
        $this->review($this->item($a, $this->pot->id), ['rating' => 5])->assertCreated();
        $this->review($this->item($b, $this->pot->id), ['rating' => 2], $other)->assertCreated();

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/products/{$this->pot->slug}")->assertJsonPath('data.rating', ['average' => '3.5', 'count' => 2]);

        ProductReview::query()->where('rating', 2)->update(['status' => 'hidden']);
        ProductCacheVersion::bump($this->pot->id); // done by the moderation service in batch 2
        $this->getJson("/api/v1/products/{$this->pot->slug}")->assertJsonPath('data.rating', ['average' => '5.0', 'count' => 1]);
        $this->getJson("/api/v1/products/{$this->pot->slug}/reviews")->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/products/{$this->pan->slug}")->assertJsonPath('data.rating', ['average' => null, 'count' => 0]);
    }

    public function test_only_delivered_lines_of_ones_own_orders_not_fully_returned(): void
    {
        $pending = $this->order([$this->pot->id => 1]);
        $this->review($this->item($pending, $this->pot->id), ['rating' => 5])->assertConflict(); // not delivered yet

        $delivered = $this->collect($this->order([$this->pot->id => 1, $this->pan->id => 1]));
        $this->review($this->item($delivered, $this->pot->id), ['rating' => 5], $this->customer())->assertNotFound(); // someone else's line
        $this->review(999999, ['rating' => 5])->assertNotFound();

        DB::table('order_items')->where('id', $this->item($delivered, $this->pan->id))->update(['returned_quantity' => 1]);
        $this->review($this->item($delivered, $this->pan->id), ['rating' => 1])->assertConflict(); // fully returned

        $this->review($this->item($delivered, $this->pot->id), ['rating' => 6])->assertUnprocessable()->assertJsonValidationErrors('rating');
        $this->review($this->item($delivered, $this->pot->id), ['rating' => 0])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->postJson('/api/v1/order-items/'.$this->item($delivered, $this->pot->id).'/review', ['rating' => 5])->assertUnauthorized();
    }

    public function test_d135_markup_is_stripped(): void
    {
        $order = $this->collect($this->order([$this->pot->id => 1]));

        $this->review($this->item($order, $this->pot->id), ['rating' => 5, 'comment' => '<script>alert(1)</script>رائع <b>جداً</b> &lt;img src=x onerror=alert(2)&gt;'])
            ->assertCreated()->assertJsonPath('data.comment', 'alert(1)رائع جداً');
        $this->assertStringNotContainsString('<', (string) ProductReview::query()->value('comment'));

        $this->review($this->item($order, $this->pot->id), ['rating' => 5, 'comment' => '<p></p>'])->assertOk()->assertJsonPath('data.comment', null);
    }
}
