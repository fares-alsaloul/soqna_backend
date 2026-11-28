<?php

namespace Tests\Feature\Notifications;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Notifications\Models\UserNotification;
use Modules\Notifications\Push\FakePushSender;
use Modules\Notifications\Push\PushSender;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Resellers\Enums\ResellerApplicationStatus;
use Modules\Resellers\Events\ResellerApplicationApproved;
use Modules\Resellers\Events\ResellerApplicationRejected;
use Modules\Resellers\Events\ResellerApplicationSubmitted;
use Modules\Resellers\Models\ResellerApplication;
use Modules\Users\Models\DeviceToken;
use Tests\Feature\Payouts\PayoutTestCase;

/** P18 batch 4: marketer and staff notices (D-35, D-50, D-61, D-113, D-128, D-131). */
class MarketerNotificationTest extends PayoutTestCase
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

    public function test_d50_attributed_order_after_payment_with_product_and_quantity_only(): void
    {
        $this->customer->forceFill(['name' => 'العميلة منى', 'phone' => '+967771239999'])->save();
        DeviceToken::factory()->create(['user_id' => $this->marketer->id, 'token' => 'marketer-token-123456']);
        $order = $this->order([$this->pot->id => 2, $this->pan->id => 1]);
        $this->assertSame([], $this->types($this->marketer->id), 'D-61: nothing while the order awaits delivery');

        $this->collect($order);

        $this->assertSame(['commission_approved', 'commission_approved', 'attributed_order', 'attributed_order'], $this->types($this->marketer->id));
        $body = (string) $this->bearer($this->marketer)->getJson('/api/v1/notifications', ['Accept-Language' => 'ar'])->assertOk()
            ->assertJsonPath('data.1.body', 'طلب جديد عبر رابطك: pot × 2.')
            ->getContent();
        foreach (['منى', '+967771239999', $order->public_id, substr($order->public_id, -8), $this->customer->public_id] as $private) {
            $this->assertStringNotContainsString($private, $body, "exposes {$private}");
        }
        $this->assertStringNotContainsString('600', json_encode(UserNotification::query()->where('type', 'attributed_order')->pluck('data')) ?: '', 'D-50: no amount');

        // Push for the attributed orders only; commission approvals stay in-app (D-131).
        $this->assertCount(2, array_filter($this->push->sent, fn ($s) => $s['data']['type'] === 'attributed_order'));
        $this->assertCount(0, array_filter($this->push->sent, fn ($s) => $s['data']['type'] === 'commission_approved'));
    }

    public function test_commission_available_is_a_push_and_reversal_is_in_app(): void
    {
        DeviceToken::factory()->create(['user_id' => $this->marketer->id, 'token' => 'marketer-token-abcdef']);
        $this->earn(); // collected, then the window closed

        $this->assertCount(2, UserNotification::query()->where('user_id', $this->marketer->id)->where('type', 'commission_available')->get());
        $this->assertCount(2, array_filter($this->push->sent, fn ($s) => $s['data']['type'] === 'commission_available'));
        $this->bearer($this->marketer)->getJson('/api/v1/notifications?per_page=1', ['Accept-Language' => 'en'])
            ->assertJsonPath('data.0.body', '700.00 YER for pan is now available to withdraw.');
    }

    public function test_payout_steps_reach_the_marketer_and_finance(): void
    {
        $this->earn();
        $this->feeRule();
        $finance = $this->userWithRoles(['finance_staff']);
        $officer = $this->userWithRoles(['orders_officer']);

        $id = (string) $this->requestPayout(['request_type' => 'partial', 'amount' => '900'])->json('data.id');
        $this->assertSame(['staff_payout_requested'], $this->types($finance->id));
        $this->assertSame([], $this->types($officer->id));

        $this->actingAsStaff($finance);
        $this->postJson("/api/v1/admin/payouts/{$id}/approve", [], self::ORIGIN)->assertOk();
        Storage::fake('local', ['serve' => true]);
        $this->post("/api/v1/admin/payouts/{$id}/mark-paid", ['reference_number' => 'T-1', 'proof' => UploadedFile::fake()->image('t.png')], self::ORIGIN + ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(['payout_approved', 'payout_paid'], array_values(array_filter($this->types($this->marketer->id), fn ($t) => str_starts_with($t, 'payout_'))));
        $this->app['auth']->forgetGuards();
        $this->bearer($this->marketer)->getJson('/api/v1/notifications?per_page=1', ['Accept-Language' => 'en'])
            ->assertJsonPath('data.0.body', 'Your payout of 800.00 YER was transferred.');

        // A rejection tells the reason; the marketer's own cancellation tells nothing.
        $second = (string) $this->requestPayout(['request_type' => 'partial', 'amount' => '200'])->json('data.id');
        $this->actingAsStaff($finance);
        $this->postJson("/api/v1/admin/payouts/{$second}/reject", ['reason' => 'حساب غير مطابق'], self::ORIGIN)->assertOk();
        $third = (string) $this->requestPayout(['request_type' => 'partial', 'amount' => '200'])->json('data.id');
        $this->bearer($this->marketer)->postJson("/api/v1/payouts/{$third}/cancel")->assertOk();

        $this->assertSame(1, UserNotification::query()->where('user_id', $this->marketer->id)->where('type', 'payout_rejected')->count());
    }

    public function test_self_purchases_tell_the_marketer_nothing(): void
    {
        $this->collect($this->order([$this->pot->id => 1], buyer: $this->marketer));

        $this->assertNotContains('attributed_order', $this->types($this->marketer->id));
    }

    public function test_application_decisions_and_staff_notices(): void
    {
        $applicant = $this->customer();
        $application = ResellerApplication::factory()->create(['user_id' => $applicant->id, 'status' => ResellerApplicationStatus::Pending]);
        $sysAdmin = $this->admin; // reseller_applications.review is the system admin's (seeded grants)
        $finance = $this->userWithRoles(['finance_staff']);

        ResellerApplicationSubmitted::dispatch($application);
        $this->assertContains('staff_application_submitted', $this->types($sysAdmin->id));
        $this->assertNotContains('staff_application_submitted', $this->types($finance->id));

        $application->forceFill(['review_note' => 'صورة الهوية غير واضحة'])->save();
        ResellerApplicationRejected::dispatch($application);
        ResellerApplicationApproved::dispatch($application);
        $this->assertSame(['reseller_rejected', 'reseller_approved'], $this->types($applicant->id));
        $this->bearer($applicant)->getJson('/api/v1/notifications?per_page=1&page=2', ['Accept-Language' => 'ar'])
            ->assertJsonPath('data.0.body', 'لم يُقبل طلب الانضمام: صورة الهوية غير واضحة');
    }

    public function test_finance_is_told_about_a_transfer_to_verify(): void
    {
        Storage::fake('local');
        $finance = $this->userWithRoles(['finance_staff']);
        $order = $this->order([$this->pot->id => 1], OrderPaymentMethod::WalletTransfer);
        $wallet = (int) DB::table('payment_receiving_wallet_currencies')->value('wallet_id');
        $this->bearer($this->customer)->post("/api/v1/orders/{$order->public_id}/payment/transfer-attempts",
            ['wallet_id' => $wallet, 'reference_number' => 'TRX-9', 'proof' => UploadedFile::fake()->image('p.png')], ['Accept' => 'application/json'])->assertCreated();

        $this->assertSame(['staff_transfer_submitted'], $this->types($finance->id));
        $this->assertSame(0, UserNotification::query()->where('type', 'staff_transfer_submitted')->where('user_id', $this->customer->id)->count());
    }
}
