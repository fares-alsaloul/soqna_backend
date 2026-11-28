<?php

namespace Modules\Promotions\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Promotions\Database\Factories\PromoAdFactory;
use Modules\Promotions\Enums\PromoAudience;
use Modules\Promotions\Enums\PromoFrequency;
use Modules\Promotions\Enums\PromoLinkType;
use Modules\Promotions\Enums\PromoPlacement;

/** Table `promo_ads` (D-162). Owned by the Promotions module. */
class PromoAd extends Model
{
    /** @use HasFactory<PromoAdFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'promo_ads';

    /** Same defaults as the table, so a new ad is complete before it is reloaded. */
    protected $attributes = [
        'link_type' => 'none',
        'audience' => 'all',
        'placement' => 'popup',
        'frequency' => 'once',
        'auto_close_seconds' => 0,
        'is_active' => true,
        'priority' => 0,
    ];

    protected $fillable = [
        'name', 'placement', 'link_type', 'link_value', 'audience', 'frequency', 'frequency_days',
        'auto_close_seconds', 'starts_at', 'ends_at', 'is_active', 'priority',
    ];

    protected function casts(): array
    {
        return [
            'link_type' => PromoLinkType::class,
            'audience' => PromoAudience::class,
            'placement' => PromoPlacement::class,
            'frequency' => PromoFrequency::class,
            'frequency_days' => 'integer',
            'auto_close_seconds' => 'integer',
            'image_width' => 'integer',
            'image_height' => 'integer',
            'image_en_width' => 'integer',
            'image_en_height' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
            'priority' => 'integer',
        ];
    }

    protected static function newFactory(): PromoAdFactory
    {
        return PromoAdFactory::new();
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Enabled and inside its dates now. */
    public function scopeLive(Builder $query, ?Carbon $now = null): void
    {
        $now ??= now();
        $query->where('is_active', true)
            ->where('starts_at', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    /** disabled, scheduled, active or expired, for the admin list. */
    public function status(?Carbon $now = null): string
    {
        $now ??= now();

        return match (true) {
            ! $this->is_active => 'disabled',
            $this->starts_at->gt($now) => 'scheduled',
            $this->ends_at !== null && $this->ends_at->lte($now) => 'expired',
            default => 'active',
        };
    }
}
