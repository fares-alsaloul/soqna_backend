<?php

namespace Modules\Commissions\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ApiResponse;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Commissions\Enums\CommissionStatus;
use Modules\Commissions\Http\Controllers\MarketerCommissionController;
use Modules\Commissions\Http\Resources\CommissionPresenter;
use Modules\Commissions\Models\Commission;
use Modules\Commissions\Services\CommissionStateMachine;
use Modules\Currency\Models\Currency;
use Modules\Wallet\Enums\ResellerWalletTransactionEntryType as Entry;
use Modules\Wallet\Models\ResellerWallet;
use Modules\Wallet\Models\ResellerWalletTransaction;
use Modules\Wallet\Services\LedgerService;

/**
 * Commissions and commission wallets in the admin panel. commissions.view reads; commissions.review places and
 * decides review holds (BR-076, D-115 to D-118) and posts corrections (D-119). There is no routine approval:
 * the cycle is automatic (D-08).
 */
class AdminCommissionController extends Controller
{
    public function __construct(
        private readonly CommissionStateMachine $machine,
        private readonly LedgerService $ledger,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['sometimes', Rule::enum(CommissionStatus::class)],
            'currency' => ['sometimes', 'string', 'size:3'],
            'reseller_id' => ['sometimes', 'string', 'size:26'],
            'product_id' => ['sometimes', 'string', 'size:26'],
            'order_id' => ['sometimes', 'string', 'size:26'],
            'under_review' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = Commission::query()
            ->when(isset($f['status']), fn ($q) => $q->where('status', $f['status']))
            ->when(isset($f['currency']), fn ($q) => $q->where('currency', strtoupper((string) $f['currency'])))
            ->when(isset($f['under_review']), fn ($q) => $q->where('review_hold', (bool) $f['under_review']))
            ->when(isset($f['reseller_id']), fn ($q) => $q->whereIn('reseller_profile_id',
                DB::table('reseller_profiles as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('u.public_id', $f['reseller_id'])->select('p.id')))
            ->when(isset($f['product_id']), fn ($q) => $q->whereIn('order_item_id',
                DB::table('order_items as i')->join('products as pr', 'pr.id', '=', 'i.product_id')->where('pr.public_id', $f['product_id'])->select('i.id')))
            ->when(isset($f['order_id']), fn ($q) => $q->whereIn('order_item_id',
                DB::table('order_items as i')->join('orders as o', 'o.id', '=', 'i.order_id')->where('o.public_id', $f['order_id'])->select('i.id')))
            ->orderByDesc('id')
            ->paginate((int) ($f['per_page'] ?? 20));
        $page->setCollection($page->getCollection()->map(fn (Commission $c) => CommissionPresenter::present($c, forStaff: true)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    public function show(string $commissionId): JsonResponse
    {
        return ApiResponse::success(CommissionPresenter::present($this->find($commissionId), forStaff: true, withHistory: true));
    }

    public function hold(Request $request, string $commissionId): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $commission = $this->find($commissionId);
        if (in_array($commission->status, [CommissionStatus::Cancelled, CommissionStatus::Reversed], true) || $commission->review_hold) {
            throw new ApiException(ErrorCode::ConflictState->value, 409, 'commissions.cannot_hold');
        }

        $commission = $this->machine->hold($commission, trim((string) $data['reason']), $this->staff($request));

        return ApiResponse::success(CommissionPresenter::present($commission, forStaff: true, withHistory: true));
    }

    /** Continue (the automatic cycle resumes) or reject (cancel, or reverse when already available or paid). */
    public function releaseHold(Request $request, string $commissionId): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['continue', 'reject'])],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $commission = $this->machine->decideHold($this->find($commissionId), $data['decision'] === 'continue', trim((string) $data['reason']), $this->staff($request));

        return ApiResponse::success(CommissionPresenter::present($commission->refresh(), forStaff: true, withHistory: true));
    }

    public function wallets(Request $request): JsonResponse
    {
        $f = $request->validate([
            'reseller_id' => ['sometimes', 'string', 'size:26'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'negative' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $page = ResellerWallet::query()->with('resellerProfile.user:id,public_id,name')
            ->when(isset($f['currency']), fn ($q) => $q->where('currency', strtoupper((string) $f['currency'])))
            ->when(isset($f['negative']) && $f['negative'], fn ($q) => $q->where('available_balance', '<', 0))
            ->when(isset($f['reseller_id']), fn ($q) => $q->whereHas('resellerProfile.user', fn ($u) => $u->where('public_id', $f['reseller_id'])))
            ->orderBy('id')
            ->paginate((int) ($f['per_page'] ?? 20));
        $page->setCollection($page->getCollection()->map(fn (ResellerWallet $w) => array_merge(MarketerCommissionController::wallet($w), [
            'reseller' => ['id' => $w->resellerProfile?->user?->public_id, 'name' => $w->resellerProfile?->user?->name],
        ])));

        return ApiResponse::success(JsonResource::collection($page));
    }

    public function transactions(Request $request, int $walletId): JsonResponse
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'between:1,100']]);
        $wallet = ResellerWallet::query()->findOrFail($walletId);

        $page = ResellerWalletTransaction::query()->where('wallet_id', $wallet->id)->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 30));
        $page->setCollection($page->getCollection()->map(fn (ResellerWalletTransaction $t) => MarketerCommissionController::entry($t, true)));

        return ApiResponse::success(JsonResource::collection($page));
    }

    /** D-119: a correction on the available balance only, with a mandatory reason, audited, idempotent. */
    public function adjust(Request $request, int $walletId): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if (strlen($key) < 16 || strlen($key) > 100) {
            throw new ApiException(ErrorCode::ValidationFailed->value, 422, 'errors.validation_failed', errors: ['Idempotency-Key' => [__('orders.idempotency_key_required')]]);
        }
        $wallet = ResellerWallet::query()->findOrFail($walletId);
        $decimals = (int) Currency::query()->whereKey($wallet->currency)->value('decimal_places');
        $data = $request->validate([
            'direction' => ['required', Rule::in(['credit', 'debit'])],
            'amount' => ['required', 'string', 'regex:'.($decimals > 0 ? '/^\d{1,16}(\.\d{1,'.$decimals.'})?$/' : '/^\d{1,16}$/')],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $staff = $this->staff($request);
        $credit = $data['direction'] === 'credit';

        $entry = $this->ledger->post($wallet->reseller_profile_id, $wallet->currency, Entry::Adjustment,
            $credit ? null : 'available', $credit ? 'available' : null, (string) $data['amount'],
            'adjustment:'.hash('sha256', $wallet->id.':'.$key), ['note' => trim((string) $data['reason']), 'actor' => $staff]);
        $this->audit->record('wallets.adjusted', $wallet, after: ['direction' => $data['direction'], 'amount' => $data['amount'], 'currency' => $wallet->currency],
            actor: $staff, meta: ['reason' => $data['reason'], 'entry' => $entry->public_id]);

        return ApiResponse::success(['entry' => MarketerCommissionController::entry($entry, true), 'wallet' => MarketerCommissionController::wallet($wallet->refresh())], status: 201);
    }

    private function find(string $commissionId): Commission
    {
        return Commission::query()->where('public_id', $commissionId)->firstOrFail();
    }

    private function staff(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
