<?php

namespace Modules\Reels\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Modules\Reels\Database\Factories\ReelLikeFactory;

/** Table `reel_likes` (docs/database/data-dictionary.md). Owned by the Reels module. */
class ReelLike extends Pivot
{
    /** @use HasFactory<ReelLikeFactory> */
    use HasFactory;

    protected $table = 'reel_likes';

    public $incrementing = false;

    public const UPDATED_AT = null;

    /** This pivot table has created_at only; a Pivot otherwise inherits its parent model's updated_at column. */
    public function getUpdatedAtColumn(): ?string
    {
        return null;
    }

    protected $fillable = ['reel_id', 'user_id'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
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

    protected static function newFactory(): ReelLikeFactory
    {
        return ReelLikeFactory::new();
    }
}
