<?php

namespace Modules\Orders\Services;

use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Api\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Auth\Enums\OtpCodePurpose;
use Modules\Auth\Events\UserRegistered;
use Modules\Auth\Models\Role;
use Modules\Auth\Services\OtpService;
use Modules\Cart\Models\Cart;
use Modules\Orders\Enums\OrderPaymentMethod;
use Modules\Orders\Models\Order;
use Modules\Referrals\Models\ReferralVisitor;
use Modules\Users\Models\Address;

/**
 * Checkout without signing in (D-166). The phone is confirmed by an OTP for every guest order, then:
 * - no account for that phone: a buyer row is made. With "create an account" it is a normal customer account
 *   (the password given); without it, a guest row (is_guest, no usable password) that a later registration
 *   with the same phone turns into an account, with its orders;
 * - a guest row already: reused, and upgraded when the box is ticked;
 * - a normal account already: the order joins it (the OTP proves the phone is theirs).
 * The address is saved on the buyer, and the order is placed from the device's guest cart through the same
 * CheckoutService as a signed-in order. A session token comes back so this device can follow the order and
 * send a wallet transfer proof.
 */
class GuestCheckoutService
{
    public function __construct(
        private readonly OtpService $otp,
        private readonly CheckoutService $checkout,
        private readonly AuditLogger $audit,
    ) {}

    public function requestOtp(string $phone): void
    {
        $this->otp->issue($phone, OtpCodePurpose::GuestCheckout, app()->getLocale());
    }

    /**
     * @param  array{name: string, phone: string, otp: string, delivery_zone_id: int, address_line: string, landmark: ?string, create_account: bool, password: ?string}  $buyer
     * @return array{order: Order, created: bool, user: User, token: ?string, account: string}
     */
    public function place(
        array $buyer,
        Cart $cart,
        OrderPaymentMethod $method,
        string $currency,
        string $idempotencyKey,
        ?string $expectedTotal,
        ?ReferralVisitor $visitor,
        string $deviceName,
        ?string $visitorToken = null,
    ): array {
        // A retry with the same key returns the first order without asking for a new code.
        $known = User::query()->where('phone', $buyer['phone'])->first();
        if ($known !== null) {
            $existing = Order::query()->where('checkout_key', hash('sha256', $known->id.':'.$idempotencyKey))->first();
            if ($existing !== null) {
                return ['order' => $existing, 'created' => false, 'user' => $known, 'token' => null, 'account' => $this->accountState($known, false)];
            }
        }

        $this->otp->verify($buyer['phone'], OtpCodePurpose::GuestCheckout, $buyer['otp']);

        [$user, $account] = DB::transaction(fn (): array => $this->buyer($buyer));

        $address = new Address;
        $address->forceFill([
            'user_id' => $user->id,
            'recipient_name' => $buyer['name'],
            'phone' => $buyer['phone'],
            'delivery_zone_id' => $buyer['delivery_zone_id'],
            'address_line' => $buyer['address_line'],
            'landmark' => $buyer['landmark'],
            'is_default' => ! Address::query()->where('user_id', $user->id)->where('is_default', true)->where('is_active', true)->exists(),
            'is_active' => true,
        ])->save();
        $address->load('deliveryZone');

        $result = $this->checkout->place($user, $address, $method, $currency, $idempotencyKey, $expectedTotal, $visitor, $cart);

        if ($account === 'created') {
            UserRegistered::dispatch($user, $visitorToken);
        }
        $this->audit->record('orders.guest_checkout', $result['order'], actor: $user, meta: ['account' => $account]);

        return [
            ...$result,
            'user' => $user,
            'token' => $user->createToken($deviceName)->plainTextToken,
            'account' => $account,
        ];
    }

    /**
     * @param  array{name: string, phone: string, create_account: bool, password: ?string}  $buyer
     * @return array{0: User, 1: string} the buyer and created | upgraded | existing | guest
     */
    private function buyer(array $buyer): array
    {
        /** @var User|null $user */
        $user = User::query()->where('phone', $buyer['phone'])->lockForUpdate()->first();
        $wantsAccount = $buyer['create_account'] && $buyer['password'] !== null;

        if ($user !== null) {
            if ($user->status === UserStatus::Suspended) {
                throw new ApiException('ACCOUNT_SUSPENDED', 403, 'auth.account_suspended');
            }
            // A staff account (admin panel) is not a customer: its orders could not be opened, and buying must
            // never grant it a customer role. Checked after the code, so the phone owner alone learns this.
            if (! $user->is_guest && ! $user->roles()->whereIn('code', ['customer', 'reseller'])->exists()) {
                throw new ApiException('PHONE_BELONGS_TO_STAFF', 409, 'orders.guest_phone_staff');
            }
            if ($user->is_guest && $wantsAccount) {
                $user->forceFill(['name' => $buyer['name'], 'password' => $buyer['password'], 'is_guest' => false])->save();

                return [$user, 'upgraded'];
            }

            return [$user, $this->accountState($user, false)];
        }

        $user = new User;
        $user->forceFill([
            'name' => $buyer['name'],
            'phone' => $buyer['phone'],
            // A guest has no password anyone knows; registering or "forgot password" gives it one.
            'password' => $wantsAccount ? $buyer['password'] : Str::random(64),
            'is_guest' => ! $wantsAccount,
            'phone_verified_at' => now(),
            'preferred_locale' => in_array(app()->getLocale(), ['ar', 'en'], true) ? app()->getLocale() : 'ar',
        ])->save();
        // A guest buyer has the customer role too, so the order screens and the payment proof work the same.
        $user->roles()->attach(Role::query()->where('code', 'customer')->value('id'));

        return [$user->refresh(), $wantsAccount ? 'created' : 'guest'];
    }

    private function accountState(User $user, bool $created): string
    {
        return $created ? 'created' : ($user->is_guest ? 'guest' : 'existing');
    }
}
