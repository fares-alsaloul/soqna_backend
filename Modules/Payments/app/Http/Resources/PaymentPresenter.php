<?php

namespace Modules\Payments\Http\Resources;

use Modules\Catalog\Http\Resources\PublicPresenter;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\PaymentReceivingWallet;
use Modules\Payments\Models\PaymentTransferAttempt;

/** Payment as the customer sees it; staff also see who collected a COD payment and when (D-53). */
class PaymentPresenter
{
    /**
     * D-170: a wallet's logo and the app to open (Android package id, iPhone link), for customers and staff.
     *
     * @return array{logo_url: string|null, android_package: string|null, ios_url: string|null}
     */
    public static function walletApp(PaymentReceivingWallet $wallet): array
    {
        return [
            'logo_url' => PublicPresenter::url($wallet->logo_path),
            'android_package' => $wallet->android_package,
            'ios_url' => $wallet->ios_url,
        ];
    }

    /** @return array<string, mixed> */
    public static function present(Payment $payment, bool $forStaff = false): array
    {
        $money = fn (mixed $amount) => $amount === null ? null : ['amount' => (string) $amount, 'currency' => $payment->currency];

        $data = [
            'id' => $payment->public_id,
            'method' => $payment->method->value,
            'status' => $payment->status->value,
            'amount' => $money($payment->amount),
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'attempts' => $payment->paymentTransferAttempts()->orderBy('id')->get()
                ->map(fn (PaymentTransferAttempt $a) => self::attempt($a))->values()->all(),
        ];

        if ($forStaff) {
            $data['collection'] = $payment->collected_at === null ? null : [
                'amount' => $money($payment->collected_amount),
                'collected_by' => $payment->collectedBy === null ? null : ['id' => $payment->collectedBy->public_id, 'name' => $payment->collectedBy->name],
                'collected_at' => $payment->collected_at->toIso8601String(),
            ];
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public static function attempt(PaymentTransferAttempt $attempt): array
    {
        return [
            'id' => $attempt->public_id,
            'status' => $attempt->status->value,
            'wallet' => ['type' => $attempt->wallet_type_snapshot, 'number' => $attempt->wallet_number_snapshot, 'holder_name' => $attempt->holder_name_snapshot],
            'reference_number' => $attempt->reference_number,
            'expected_amount' => ['amount' => (string) $attempt->expected_amount, 'currency' => $attempt->currency],
            'claimed_amount' => $attempt->claimed_amount === null ? null : ['amount' => (string) $attempt->claimed_amount, 'currency' => $attempt->currency],
            'rejection_reason' => $attempt->rejection_reason,
            'submitted_at' => $attempt->submitted_at->toIso8601String(),
            'reviewed_at' => $attempt->reviewed_at?->toIso8601String(),
        ];
    }
}
