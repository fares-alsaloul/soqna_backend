<?php

namespace Modules\Referrals\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Reels\Models\Reel;
use Modules\Referrals\Database\Factories\ReferralClickFactory;
use Modules\Referrals\Enums\ReferralClickEventType;
use Modules\Referrals\Enums\ReferralClickLandingType;

/** Table `referral_clicks` (docs/database/data-dictionary.md). Owned by the Referrals module. */
class ReferralClick extends Model
{
    /** @use HasFactory<ReferralClickFactory> */
    use HasFactory;

    protected $table = 'referral_clicks';

    public const UPDATED_AT = null;

    protected $fillable = ['referral_link_id', 'visitor_id', 'user_id', 'event_type', 'landing_type', 'reel_id', 'source_platform', 'utm_source', 'utm_medium', 'utm_campaign', 'referrer_url', 'ip_hash', 'user_agent_hash', 'is_bot', 'is_duplicate', 'is_qualified'];

    protected function casts(): array
    {
        return [
            'event_type' => ReferralClickEventType::class,
            'landing_type' => ReferralClickLandingType::class,
            'is_bot' => 'boolean',
            'is_duplicate' => 'boolean',
            'is_qualified' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ReferralLink, $this> */
    public function referralLink(): BelongsTo
    {
        return $this->belongsTo(ReferralLink::class, 'referral_link_id', 'id');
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

    /** @return BelongsTo<Reel, $this> */
    public function reel(): BelongsTo
    {
        return $this->belongsTo(Reel::class, 'reel_id', 'id');
    }

    protected static function newFactory(): ReferralClickFactory
    {
        return ReferralClickFactory::new();
    }
}
