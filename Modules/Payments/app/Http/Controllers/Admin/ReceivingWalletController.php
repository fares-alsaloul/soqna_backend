<?php

namespace Modules\Payments\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Payments\Http\Resources\PaymentPresenter;
use Modules\Payments\Models\PaymentReceivingWallet;
use Modules\Payments\Services\ReceivingWalletService;
use Modules\Payments\Services\WalletLogoService;

/** Receiving wallets in the admin panel (payment_wallets.manage, D-92, D-102). */
class ReceivingWalletController extends Controller
{
    public function __construct(
        private readonly ReceivingWalletService $wallets,
        private readonly WalletLogoService $logos,
    ) {}

    public function index(): JsonResponse
    {
        $all = PaymentReceivingWallet::query()->orderBy('sort_order')->orderBy('id')->get();
        $currencies = $this->wallets->currencyMap($all->pluck('id')->all());

        return ApiResponse::success($all->map(fn (PaymentReceivingWallet $w) => $this->present($w, $currencies[$w->id] ?? []))->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'wallet_type' => ['required', 'string', 'max:64'],
            'wallet_number' => ['required', 'string', 'max:64', 'regex:/^[0-9+\- ]+$/',
                Rule::unique('payment_receiving_wallets')->where('wallet_type', $request->input('wallet_type'))],
            'holder_name' => ['required', 'string', 'max:150'],
            ...$this->appRules(),
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'between:-32768,32767'],
            ...$this->currencyRules(required: true),
        ]);

        $wallet = $this->wallets->create($data, $this->codes($data['currencies']), $this->actor($request));

        return ApiResponse::success($this->present($wallet, $this->wallets->currenciesOf($wallet)), status: 201);
    }

    public function update(Request $request, int $walletId): JsonResponse
    {
        $wallet = PaymentReceivingWallet::query()->findOrFail($walletId);
        $data = $request->validate([
            'wallet_type' => ['sometimes', 'string', 'max:64'],
            'wallet_number' => ['sometimes', 'string', 'max:64', 'regex:/^[0-9+\- ]+$/',
                Rule::unique('payment_receiving_wallets')->where('wallet_type', $request->input('wallet_type', $wallet->wallet_type))->ignore($wallet->id)],
            'holder_name' => ['sometimes', 'string', 'max:150'],
            ...$this->appRules(),
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'between:-32768,32767'],
            ...$this->currencyRules(required: false),
        ]);

        $wallet = $this->wallets->update($wallet, $data, isset($data['currencies']) ? $this->codes($data['currencies']) : null, $this->actor($request));

        return ApiResponse::success($this->present($wallet, $this->wallets->currenciesOf($wallet)));
    }

    /** D-170: only a wallet that never received a transfer; otherwise 409 (deactivate it instead). */
    public function destroy(Request $request, int $walletId): JsonResponse
    {
        $this->wallets->delete(PaymentReceivingWallet::query()->findOrFail($walletId), $this->actor($request));

        return ApiResponse::success();
    }

    /** D-170 upload: PNG, JPEG or WebP; the service checks the size and decodes it. */
    public function storeLogo(Request $request, int $walletId): JsonResponse
    {
        $wallet = PaymentReceivingWallet::query()->findOrFail($walletId);
        $request->validate(['logo' => ['required', 'file', 'mimes:jpeg,png,webp', 'max:2048']]);
        $wallet = $this->logos->upload($wallet, $request->file('logo'));

        return ApiResponse::success($this->present($wallet, $this->wallets->currenciesOf($wallet)));
    }

    public function destroyLogo(int $walletId): JsonResponse
    {
        $wallet = $this->logos->remove(PaymentReceivingWallet::query()->findOrFail($walletId));

        return ApiResponse::success($this->present($wallet, $this->wallets->currenciesOf($wallet)));
    }

    /**
     * D-170: the wallet app to open. An Android package id (com.example.app) and an https link for iPhone
     * (its App Store page). Both optional; null clears.
     *
     * @return array<string, list<mixed>>
     */
    private function appRules(): array
    {
        return [
            'android_package' => ['sometimes', 'nullable', 'string', 'max:150', 'regex:/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/'],
            'ios_url' => ['sometimes', 'nullable', 'string', 'max:255', 'url:https'],
        ];
    }

    /** @return array<string, list<mixed>> */
    private function currencyRules(bool $required): array
    {
        return [
            'currencies' => [$required ? 'required' : 'sometimes', 'array', 'min:1', 'max:10'],
            'currencies.*' => ['string', 'size:3', Rule::exists('currencies', 'code')->where('is_active', true)],
        ];
    }

    /**
     * @param  array<mixed>  $codes
     * @return list<string>
     */
    private function codes(array $codes): array
    {
        return array_values(array_unique(array_map(fn ($c) => strtoupper((string) $c), $codes)));
    }

    /**
     * @param  list<string>  $currencies
     * @return array<string, mixed>
     */
    private function present(PaymentReceivingWallet $wallet, array $currencies): array
    {
        return [
            'id' => $wallet->id,
            'wallet_type' => $wallet->wallet_type,
            'wallet_number' => $wallet->wallet_number,
            'holder_name' => $wallet->holder_name,
            ...PaymentPresenter::walletApp($wallet),
            'currencies' => $currencies,
            'is_active' => $wallet->is_active,
            'sort_order' => $wallet->sort_order,
            'updated_at' => ($wallet->updated_at ?? $wallet->created_at)->toIso8601String(),
        ];
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
