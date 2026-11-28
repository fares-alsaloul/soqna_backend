<?php

namespace Modules\Referrals\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Referrals\Database\Factories\ReferralVisitorFactory;

/** Table `referral_visitors` (docs/database/data-dictionary.md). Owned by the Referrals module. */
class ReferralVisitor extends Model
{
    /** @use HasFactory<ReferralVisitorFactory> */
    use HasFactory;

    protected $table = 'referral_visitors';

    public $timestamps = false;

    protected $fillable = ['user_id', 'linked_at', 'first_seen_at', 'last_seen_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'linked_at' => 'datetime',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    protected static function newFactory(): ReferralVisitorFactory
    {
        return ReferralVisitorFactory::new();
    }
}
