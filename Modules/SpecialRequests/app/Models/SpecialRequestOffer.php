<?php

namespace Modules\SpecialRequests\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Currency\Models\Currency;
use Modules\SpecialRequests\Database\Factories\SpecialRequestOfferFactory;
use Modules\SpecialRequests\Enums\SpecialRequestOfferStatus;

/** Table `special_request_offers` (docs/database/data-dictionary.md). Owned by the SpecialRequests module. */
class SpecialRequestOffer extends Model
{
    /** @use HasFactory<SpecialRequestOfferFactory> */
    use HasFactory;

    protected $table = 'special_request_offers';

    public const UPDATED_AT = null;

    protected $fillable = ['special_request_id', 'price', 'currency', 'availability_days', 'response_deadline_at', 'responded_at'];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'availability_days' => 'integer',
            'response_deadline_at' => 'datetime',
            'status' => SpecialRequestOfferStatus::class,
            'responded_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SpecialRequest, $this> */
    public function specialRequest(): BelongsTo
    {
        return $this->belongsTo(SpecialRequest::class, 'special_request_id', 'id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyRecord(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    protected static function newFactory(): SpecialRequestOfferFactory
    {
        return SpecialRequestOfferFactory::new();
    }
}
