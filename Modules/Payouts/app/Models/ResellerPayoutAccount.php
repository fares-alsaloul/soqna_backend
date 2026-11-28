<?php

namespace Modules\Payouts\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Payouts\Database\Factories\ResellerPayoutAccountFactory;
use Modules\Payouts\Enums\ResellerPayoutAccountMethodType;
use Modules\Resellers\Models\ResellerProfile;

/** Table `reseller_payout_accounts` (docs/database/data-dictionary.md). Owned by the Payouts module. */
class ResellerPayoutAccount extends Model
{
    /** @use HasFactory<ResellerPayoutAccountFactory> */
    use HasFactory;

    protected $table = 'reseller_payout_accounts';

    protected $fillable = ['reseller_profile_id', 'method_type', 'method_name', 'account_details_encrypted', 'is_default', 'is_active', 'otp_verified_at'];

    protected function casts(): array
    {
        return [
            'method_type' => ResellerPayoutAccountMethodType::class,
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'otp_verified_at' => 'datetime',
            // D-25: account details encrypted at application level (APP_KEY), never stored in clear.
            'account_details_encrypted' => 'encrypted:array',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ResellerProfile, $this> */
    public function resellerProfile(): BelongsTo
    {
        return $this->belongsTo(ResellerProfile::class, 'reseller_profile_id', 'id');
    }

    protected static function newFactory(): ResellerPayoutAccountFactory
    {
        return ResellerPayoutAccountFactory::new();
    }
}
