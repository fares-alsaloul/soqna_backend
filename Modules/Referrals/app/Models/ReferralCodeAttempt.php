<?php

namespace Modules\Referrals\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Referrals\Database\Factories\ReferralCodeAttemptFactory;

/** Table `referral_code_attempts` (docs/database/data-dictionary.md). Owned by the Referrals module. */
class ReferralCodeAttempt extends Model
{
    /** @use HasFactory<ReferralCodeAttemptFactory> */
    use HasFactory;

    protected $table = 'referral_code_attempts';

    public const UPDATED_AT = null;

    protected $fillable = ['visitor_id', 'user_id', 'entered_code', 'is_successful', 'ip_hash'];

    protected function casts(): array
    {
        return [
            'is_successful' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ReferralVisitor, $this> */
    public function visitor(): BelongsTo
    {
        return $this->belongsTo(ReferralVisitor::class, 'visitor_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    protected static function newFactory(): ReferralCodeAttemptFactory
    {
        return ReferralCodeAttemptFactory::new();
    }
}
