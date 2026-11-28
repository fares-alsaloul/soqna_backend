<?php

namespace Modules\SpecialRequests\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Catalog\Models\Product;
use Modules\SpecialRequests\Database\Factories\SpecialRequestFactory;
use Modules\SpecialRequests\Enums\SpecialRequestStatus;

/** Table `special_requests` (docs/database/data-dictionary.md). Owned by the SpecialRequests module. */
class SpecialRequest extends Model
{
    /** @use HasFactory<SpecialRequestFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'special_requests';

    protected $fillable = ['user_id', 'description', 'assigned_to', 'product_id'];

    protected function casts(): array
    {
        return [
            'status' => SpecialRequestStatus::class,
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to', 'id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    /** @return HasMany<SpecialRequestImage, $this> */
    public function specialRequestImages(): HasMany
    {
        return $this->hasMany(SpecialRequestImage::class, 'special_request_id');
    }

    /** @return HasMany<SpecialRequestStatusHistory, $this> */
    public function specialRequestStatusHistories(): HasMany
    {
        return $this->hasMany(SpecialRequestStatusHistory::class, 'special_request_id');
    }

    /** @return HasMany<SpecialRequestOffer, $this> */
    public function specialRequestOffers(): HasMany
    {
        return $this->hasMany(SpecialRequestOffer::class, 'special_request_id');
    }

    protected static function newFactory(): SpecialRequestFactory
    {
        return SpecialRequestFactory::new();
    }
}
