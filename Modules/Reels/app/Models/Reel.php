<?php

namespace Modules\Reels\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Reels\Database\Factories\ReelFactory;
use Modules\Reels\Enums\ReelStatus;
use Modules\Referrals\Models\ReferralClick;

/** Table `reels` (docs/database/data-dictionary.md). Owned by the Reels module. */
class Reel extends Model
{
    /** @use HasFactory<ReelFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'reels';

    protected $fillable = ['video_path', 'thumbnail_path', 'duration_seconds', 'size_bytes', 'sort_order', 'published_at'];

    protected function casts(): array
    {
        return [
            'duration_seconds' => 'integer',
            'size_bytes' => 'integer',
            'share_count' => 'integer',
            'status' => ReelStatus::class,
            'sort_order' => 'integer',
            'published_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by', 'id');
    }

    /** @return HasMany<ReelView, $this> */
    public function reelViews(): HasMany
    {
        return $this->hasMany(ReelView::class, 'reel_id');
    }

    /** @return HasMany<ReelProduct, $this> */
    public function reelProducts(): HasMany
    {
        return $this->hasMany(ReelProduct::class, 'reel_id');
    }

    /** @return HasMany<ReelLike, $this> */
    public function reelLikes(): HasMany
    {
        return $this->hasMany(ReelLike::class, 'reel_id');
    }

    /** @return HasMany<ReferralClick, $this> */
    public function referralClicks(): HasMany
    {
        return $this->hasMany(ReferralClick::class, 'reel_id');
    }

    protected static function newFactory(): ReelFactory
    {
        return ReelFactory::new();
    }
}
