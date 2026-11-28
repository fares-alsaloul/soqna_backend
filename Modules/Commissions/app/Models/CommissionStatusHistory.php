<?php

namespace Modules\Commissions\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Commissions\Database\Factories\CommissionStatusHistoryFactory;

/** Table `commission_status_history` (docs/database/data-dictionary.md). Owned by the Commissions module. */
class CommissionStatusHistory extends Model
{
    /** @use HasFactory<CommissionStatusHistoryFactory> */
    use HasFactory;

    protected $table = 'commission_status_history';

    public const UPDATED_AT = null;

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Commission, $this> */
    public function commission(): BelongsTo
    {
        return $this->belongsTo(Commission::class, 'commission_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id', 'id');
    }

    protected static function newFactory(): CommissionStatusHistoryFactory
    {
        return CommissionStatusHistoryFactory::new();
    }
}
