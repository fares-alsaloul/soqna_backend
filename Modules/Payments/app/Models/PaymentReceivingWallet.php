<?php

namespace Modules\Payments\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Payments\Database\Factories\PaymentReceivingWalletFactory;

/** Table `payment_receiving_wallets` (docs/database/data-dictionary.md). Owned by the Payments module. */
class PaymentReceivingWallet extends Model
{
    /** @use HasFactory<PaymentReceivingWalletFactory> */
    use HasFactory;

    protected $table = 'payment_receiving_wallets';

    protected $fillable = ['wallet_type', 'wallet_number', 'holder_name', 'android_package', 'ios_url', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by', 'id');
    }

    protected static function newFactory(): PaymentReceivingWalletFactory
    {
        return PaymentReceivingWalletFactory::new();
    }
}
