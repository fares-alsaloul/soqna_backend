<?php

namespace Modules\Payments\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Payments\Models\PaymentReceivingWallet;

/**
 * The store's receiving wallets for "wallet transfer" (D-92). Not the marketers' commission wallets (K-08).
 *
 * Each wallet declares the currencies it accepts and is offered only for an order in one of them (D-102). Wallet
 * transfer is available for a currency while at least one active wallet accepts it (D-87). Changes are audited;
 * attempts already submitted keep their own wallet snapshot (DD-15), so editing a wallet never rewrites them.
 */
class ReceivingWalletService
{
    /** What staff edit on a wallet (the logo has its own upload, WalletLogoService). */
    public const FIELDS = ['wallet_type', 'wallet_number', 'holder_name', 'android_package', 'ios_url', 'is_active', 'sort_order'];

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return Builder<PaymentReceivingWallet> */
    public function activeFor(string $currency): Builder
    {
        return PaymentReceivingWallet::query()
            ->where('is_active', true)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('payment_receiving_wallet_currencies as c')
                ->whereColumn('c.wallet_id', 'payment_receiving_wallets.id')->where('c.currency', $currency))
            ->orderBy('sort_order')->orderBy('id');
    }

    public function availableFor(string $currency): bool
    {
        return $this->activeFor($currency)->exists();
    }

    /**
     * @param  array{wallet_type: string, wallet_number: string, holder_name: string, android_package?: string|null, ios_url?: string|null, is_active?: bool, sort_order?: int}  $data
     * @param  list<string>  $currencies
     */
    public function create(array $data, array $currencies, User $actor): PaymentReceivingWallet
    {
        $wallet = DB::transaction(function () use ($data, $currencies, $actor): PaymentReceivingWallet {
            $wallet = new PaymentReceivingWallet;
            $wallet->forceFill([
                'wallet_type' => $data['wallet_type'],
                'wallet_number' => $data['wallet_number'],
                'holder_name' => $data['holder_name'],
                'android_package' => $data['android_package'] ?? null,
                'ios_url' => $data['ios_url'] ?? null,
                'is_active' => $data['is_active'] ?? true,
                'sort_order' => $data['sort_order'] ?? 0,
                'created_by' => $actor->id,
            ])->save();
            $this->syncCurrencies($wallet, $currencies);

            return $wallet;
        });

        $this->audit->record('payments.receiving_wallet_created', $wallet, after: $this->snapshot($wallet), actor: $actor);

        return $wallet;
    }

    /**
     * @param  array<string, mixed>  $data  any of wallet_type, wallet_number, holder_name, android_package, ios_url, is_active, sort_order
     * @param  list<string>|null  $currencies  null keeps the current list
     */
    public function update(PaymentReceivingWallet $wallet, array $data, ?array $currencies, User $actor): PaymentReceivingWallet
    {
        $before = $this->snapshot($wallet);

        DB::transaction(function () use ($wallet, $data, $currencies, $actor): void {
            $wallet->forceFill(array_merge(
                array_intersect_key($data, array_flip(self::FIELDS)),
                ['updated_by' => $actor->id],
            ))->save();
            if ($currencies !== null) {
                $this->syncCurrencies($wallet, $currencies);
            }
        });

        $this->audit->record('payments.receiving_wallet_updated', $wallet, before: $before, after: $this->snapshot($wallet), actor: $actor);

        return $wallet;
    }

    /**
     * Deletes a wallet no transfer was sent to, with its currencies and logo (D-170). A wallet that received
     * transfers stays, because those attempts point at it: it can only be deactivated.
     */
    public function delete(PaymentReceivingWallet $wallet, User $actor): void
    {
        if (DB::table('payment_transfer_attempts')->where('wallet_id', $wallet->id)->exists()) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'payments.wallet_in_use');
        }
        $before = $this->snapshot($wallet);
        $logo = $wallet->logo_path;

        DB::transaction(function () use ($wallet): void {
            DB::table('payment_receiving_wallet_currencies')->where('wallet_id', $wallet->id)->delete();
            $wallet->delete();
        });
        if ($logo !== null && $logo !== '') {
            Storage::disk((string) config('souqna.catalog.images.disk'))->delete($logo);
        }

        $this->audit->record('payments.receiving_wallet_deleted', $wallet, before: $before, actor: $actor);
    }

    /** @return list<string> */
    public function currenciesOf(PaymentReceivingWallet $wallet): array
    {
        return $this->currencyMap([$wallet->id])[$wallet->id] ?? [];
    }

    /**
     * @param  array<int, int>  $walletIds
     * @return array<int, list<string>> wallet id => currency codes
     */
    public function currencyMap(array $walletIds): array
    {
        $map = [];
        $rows = DB::table('payment_receiving_wallet_currencies')->whereIn('wallet_id', $walletIds)->orderBy('currency')->get(['wallet_id', 'currency']);
        foreach ($rows as $row) {
            $map[(int) $row->wallet_id][] = (string) $row->currency;
        }

        return $map;
    }

    /** @param  list<string>  $currencies */
    private function syncCurrencies(PaymentReceivingWallet $wallet, array $currencies): void
    {
        DB::table('payment_receiving_wallet_currencies')->where('wallet_id', $wallet->id)->delete();
        DB::table('payment_receiving_wallet_currencies')->insert(array_map(
            fn (string $code) => ['wallet_id' => $wallet->id, 'currency' => $code],
            array_values(array_unique($currencies)),
        ));
    }

    /** @return array<string, mixed> */
    private function snapshot(PaymentReceivingWallet $wallet): array
    {
        return array_merge($wallet->only(self::FIELDS), ['currencies' => $this->currenciesOf($wallet)]);
    }
}
