<?php

namespace Modules\Resellers\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Commissions\Models\Commission;
use Modules\Payouts\Models\PayoutRequest;
use Modules\Payouts\Models\ResellerPayoutAccount;
use Modules\Referrals\Models\ReferralLink;
use Modules\Resellers\Database\Factories\ResellerProfileFactory;
use Modules\Resellers\Enums\ResellerProfileStatus;
use Modules\Wallet\Models\ResellerWallet;

/** Table `reseller_profiles` (docs/database/data-dictionary.md). Owned by the Resellers module. */
class ResellerProfile extends Model
{
    /** @use HasFactory<ResellerProfileFactory> */
    use HasFactory;

    protected $table = 'reseller_profiles';

    protected $fillable = ['user_id', 'application_id', 'suspension_reason'];

    protected function casts(): array
    {
        return [
            'status' => ResellerProfileStatus::class,
            'approved_at' => 'datetime',
            'suspended_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /** @return BelongsTo<ResellerApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(ResellerApplication::class, 'application_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function suspendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suspended_by', 'id');
    }

    /** @return HasMany<ReferralLink, $this> */
    public function referralLinks(): HasMany
    {
        return $this->hasMany(ReferralLink::class, 'reseller_profile_id');
    }

    /** @return HasMany<Commission, $this> */
    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class, 'reseller_profile_id');
    }

    /** @return HasMany<ResellerWallet, $this> */
    public function resellerWallets(): HasMany
    {
        return $this->hasMany(ResellerWallet::class, 'reseller_profile_id');
    }

    /** @return HasMany<ResellerPayoutAccount, $this> */
    public function resellerPayoutAccounts(): HasMany
    {
        return $this->hasMany(ResellerPayoutAccount::class, 'reseller_profile_id');
    }

    /** @return HasMany<PayoutRequest, $this> */
    public function payoutRequests(): HasMany
    {
        return $this->hasMany(PayoutRequest::class, 'reseller_profile_id');
    }

    protected static function newFactory(): ResellerProfileFactory
    {
        return ResellerProfileFactory::new();
    }
}
