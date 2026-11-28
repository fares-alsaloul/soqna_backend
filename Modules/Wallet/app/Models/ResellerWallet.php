<?php

namespace Modules\Wallet\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Currency\Models\Currency;
use Modules\Resellers\Models\ResellerProfile;
use Modules\Wallet\Database\Factories\ResellerWalletFactory;

/** Table `reseller_wallets` (docs/database/data-dictionary.md). Owned by the Wallet module. */
class ResellerWallet extends Model
{
    /** @use HasFactory<ResellerWalletFactory> */
    use HasFactory;

    protected $table = 'reseller_wallets';

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'pending_balance' => 'decimal:2',
            'approved_balance' => 'decimal:2',
            'available_balance' => 'decimal:2',
            'reserved_balance' => 'decimal:2',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ResellerProfile, $this> */
    public function resellerProfile(): BelongsTo
    {
        return $this->belongsTo(ResellerProfile::class, 'reseller_profile_id', 'id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyRecord(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    protected static function newFactory(): ResellerWalletFactory
    {
        return ResellerWalletFactory::new();
    }
}
