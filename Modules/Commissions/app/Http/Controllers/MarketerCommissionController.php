<?php

namespace Modules\Commissions\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;
use Modules\Commissions\Enums\CommissionStatus;
use Modules\Commissions\Http\Resources\CommissionPresenter;
use Modules\Commissions\Models\Commission;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Resellers\Services\ResellerEligibility;
use Modules\Wallet\Models\ResellerWallet;
use Modules\Wallet\Models\ResellerWalletTransaction;

/**
 * The marketer's own earnings, read-only (reseller.active, own data only, BR-013, BR-014). Another marketer's
 * commission is 404. No customer data (D-35); each currency on its own, never summed (D-16).
 */
class MarketerCommissionController extends Controller
{
    public function __construct(private readonly ResellerEligibility $eligibility) {}

    /** GET /commissions */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::enum(CommissionStatus::class)],
            'currency' => ['sometimes', 'string', 'size:3'],
            'per_page' => ['sometimes', 'integer', 'between:1,50'],
        ]);

        $page = Commission::query()->where('reseller_profile_id', $this->profile($request)->id)
            ->when(isset($data['status']), fn ($q) => $q->where('status', $data['status']))
            ->when(isset($data['currency']), fn ($q) => $q->where('currency', strtoupper((string) $data['currency'])))
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20));
        $page->setCollection($page->getCollection()->map(fn (Commission $c) => CommissionPresenter::present($c)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    /** GET /commissions/{commissionId} */
    public function show(Request $request, string $commissionId): JsonResponse
    {
        $commission = Commission::query()->where('public_id', $commissionId)->where('reseller_profile_id', $this->profile($request)->id)->firstOrFail();

        return ApiResponse::success(CommissionPresenter::present($commission, withHistory: true));
    }

    /** GET /wallets: one wallet per currency, with its four balances. */
    public function wallets(Request $request): JsonResponse
    {
        $wallets = ResellerWallet::query()->where('reseller_profile_id', $this->profile($request)->id)->orderBy('currency')->get();

        return ApiResponse::success($wallets->map(fn (ResellerWallet $w) => self::wallet($w))->values()->all());
    }

    /** GET /wallets/{currency}/transactions: the wallet's ledger, newest first. */
    public function transactions(Request $request, string $currency): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'between:1,100']]);
        $wallet = ResellerWallet::query()->where('reseller_profile_id', $this->profile($request)->id)->where('currency', strtoupper($currency))->firstOrFail();

        $page = ResellerWalletTransaction::query()->where('wallet_id', $wallet->id)->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 30));
        $page->setCollection($page->getCollection()->map(fn (ResellerWalletTransaction $t) => self::entry($t, false)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    /** @return array<string, mixed> */
    public static function wallet(ResellerWallet $wallet): array
    {
        $money = fn (mixed $a) => ['amount' => (string) $a, 'currency' => $wallet->currency];

        return [
            'id' => $wallet->id,
            'currency' => $wallet->currency,
            'pending' => $money($wallet->pending_balance),
            'approved' => $money($wallet->approved_balance),
            'available' => $money($wallet->available_balance),
            'reserved' => $money($wallet->reserved_balance),
            'is_negative' => bccomp((string) $wallet->available_balance, '0', 2) < 0, // payouts blocked until settled (D-56)
        ];
    }

    /** @return array<string, mixed> */
    public static function entry(ResellerWalletTransaction $entry, bool $forStaff): array
    {
        $data = [
            'id' => $entry->public_id,
            'type' => $entry->entry_type->value,
            'from' => $entry->from_bucket,
            'to' => $entry->to_bucket,
            'amount' => ['amount' => (string) $entry->amount, 'currency' => $entry->currency],
            'commission_id' => $entry->commission_id === null ? null : Commission::query()->whereKey($entry->commission_id)->value('public_id'),
            'note' => $entry->note,
            'created_at' => $entry->created_at->toIso8601String(),
        ];
        if ($forStaff) {
            $data['created_by'] = $entry->created_by;
        }

        return $data;
    }

    private function profile(Request $request): ResellerProfile
    {
        /** @var User $user */
        $user = $request->user();

        return $this->eligibility->activeProfile($user) ?? abort(403); // reseller.active already checked
    }
}
