<?php

namespace Tests\Feature\Notifications;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Notifications\Models\UserNotification;
use Modules\Notifications\Push\FakePushSender;
use Modules\Notifications\Push\PushSender;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Events\OrderPlaced;
use Modules\Orders\Models\Order;
use Modules\Payments\Models\PaymentTransferAttempt;
use Modules\Users\Models\DeviceToken;
use Tests\Feature\Commissions\CommissionTestCase;

/** P18 batch 3: what the customer is told (D-130), only to the right person, once, never for a rollback. */
class CustomerNotificationTest extends CommissionTestCase
{
    private FakePushSender $push;

    protected function setUp(): void
    {
        parent::setUp();
        $this->push = new FakePushSender;
        $this->app->instance(PushSender::class, $this->push);
    }

    /** @return list<string> */
    private function types(int $userId): array
    {
        return UserNotification::query()->where('user_id', $userId)->orderBy('id')->pluck('type')->all();
    }

    public function test_cod_order_from_placement_to_delivery_with_one_notice_for_payment_and_delivery(): void
    {
        $order = $this->order([$this->pot->id => 1]);
        $this->assertSame(['order_placed'], $this->types($this->customer->id));

        $this->collect($order); // preparing, shipped, then collection = paid and delivered (D-107)

        $this->assertSame(['order_placed', 'order_status', 'order_status', 'order_delivered_paid'], $this->types($this->customer->id));
        $this->assertNotContains('payment_confirmed', $this->types($this->customer->id)); // D-130: not twice
        $this->bearer($this->customer)->getJson('/api/v1/notifications', ['Accept-Language' => 'ar'])->assertOk()
            ->assertJsonPath('data.1.body', 'طلبك #'.substr($order->public_id, -8).' في الطريق إليك.')
            ->assertJsonPath('data.3.link.screen', 'order')->assertJsonPath('data.3.link.id', $order->public_id);
        $this->assertSame([], array_intersect($this->types($this->marketer->id), ['order_placed', 'order_status', 'order_delivered_paid']), 'the marketer sees none of the customer notices');
    }

    public function test_wallet_transfer_rejection_then_payment_confirmed(): void
    {
        Storage::fake('local');
        $order = $this->order([$this->pot->id => 1], OrderPaymentMethod::WalletTransfer);
        $wallet = (int) DB::table('payment_receiving_wallet_currencies')->value('wallet_id');
        $this->bearer($this->customer)->post("/api/v1/orders/{$order->public_id}/payment/transfer-attempts",
            ['wallet_id' => $wallet, 'reference_number' => 'TRX-1', 'proof' => UploadedFile::fake()->image('p.png')], ['Accept' => 'application/json'])->assertCreated();
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $this->postJson('/api/v1/admin/payment-transfers/'.PaymentTransferAttempt::query()->value('public_id').'/reject', ['reason' => 'لم يصل المبلغ'], self::ORIGIN)->assertOk();
        $this->app['auth']->forgetGuards();

        $this->assertSame(['order_placed', 'transfer_rejected'], $this->types($this->customer->id));
        $this->bearer($this->customer)->getJson('/api/v1/notifications', ['Accept-Language' => 'ar'])
            ->assertJsonPath('data.0.body', 'لم يُقبل تحويلك للطلب #'.substr($order->public_id, -8).': لم يصل المبلغ. يمكنك تقديمه من جديد.');

        $this->verifyTransfer($order);
        $this->assertSame(['order_placed', 'transfer_rejected', 'payment_confirmed'], $this->types($this->customer->id));
    }

    public function test_cancellation_and_refund_notices(): void
    {
        $order = $this->order([$this->pot->id => 1], OrderPaymentMethod::WalletTransfer);
        $this->verifyTransfer($order);
        $this->actingAsStaff($this->userWithRoles(['orders_officer']));
        $this->postJson("/api/v1/admin/orders/{$order->public_id}/cancel", ['reason' => 'نفاد'], self::ORIGIN)->assertOk();
        $this->actingAsStaff($this->userWithRoles(['finance_staff']));
        $refund = (string) DB::table('refunds')->value('public_id');
        $this->post("/api/v1/admin/refunds/{$refund}/complete", ['reference_number' => 'R-1'], self::ORIGIN + ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(['order_placed', 'payment_confirmed', 'order_status', 'refund_completed'], $this->types($this->customer->id));
        $this->assertStringContainsString('11000.00 YER', (string) json_encode(UserNotification::query()->where('type', 'refund_completed')->value('data'), JSON_UNESCAPED_UNICODE));
    }

    public function test_a_repeated_event_notifies_once_and_a_rolled_back_one_never(): void
    {
        $order = $this->order([$this->pot->id => 1]);
        OrderPlaced::dispatch($order);
        $this->assertSame(1, UserNotification::query()->where('type', 'order_placed')->count());

        $other = $this->order([$this->pan->id => 1], buyer: $this->customer(['preferred_currency' => 'YER']));
        UserNotification::query()->where('user_id', $other->user_id)->delete();
        DB::beginTransaction();
        OrderPlaced::dispatch(Order::query()->findOrFail($other->id)); // dispatched after commit only
        DB::rollBack();
        $this->assertSame(0, UserNotification::query()->where('user_id', $other->user_id)->count());
    }

    public function test_the_push_carries_the_text_in_the_customers_language(): void
    {
        $this->customer->forceFill(['preferred_locale' => 'en'])->save();
        DeviceToken::factory()->create(['user_id' => $this->customer->id, 'token' => 'cust-token-1234567890']);

        $order = $this->order([$this->pot->id => 1]);

        $this->assertCount(1, $this->push->sent);
        $this->assertSame('Order received', $this->push->sent[0]['title']);
        $this->assertSame('We received your order #'.substr($order->public_id, -8).' (total 11000.00 YER).', $this->push->sent[0]['body']);
    }
}
