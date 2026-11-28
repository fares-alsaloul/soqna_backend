<?php

namespace Modules\Reels\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Reels\Database\Factories\ReelViewFactory;
use Modules\Referrals\Models\ReferralVisitor;

/** Table `reel_views` (docs/database/data-dictionary.md). Owned by the Reels module. */
class ReelView extends Model
{
    /** @use HasFactory<ReelViewFactory> */
    use HasFactory;

    protected $table = 'reel_views';

    public $timestamps = false;

    protected $fillable = ['reel_id', 'user_id', 'visitor_id', 'viewed_at'];

    protected function casts(): array
    {
        return [
            'viewed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Reel, $this> */
    public function reel(): BelongsTo
    {
        return $this->belongsTo(Reel::class, 'reel_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /** @return BelongsTo<ReferralVisitor, $this> */
    public function visitor(): BelongsTo
    {
        return $this->belongsTo(ReferralVisitor::class, 'visitor_id', 'id');
    }

    protected static function newFactory(): ReelViewFactory
    {
        return ReelViewFactory::new();
    }
}
