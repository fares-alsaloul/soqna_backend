<?php

namespace Modules\SpecialRequests\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\SpecialRequests\Database\Factories\SpecialRequestStatusHistoryFactory;

/** Table `special_request_status_history` (docs/database/data-dictionary.md). Owned by the SpecialRequests module. */
class SpecialRequestStatusHistory extends Model
{
    /** @use HasFactory<SpecialRequestStatusHistoryFactory> */
    use HasFactory;

    protected $table = 'special_request_status_history';

    public const UPDATED_AT = null;

    protected $fillable = ['special_request_id', 'from_status', 'to_status', 'actor_id', 'note'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SpecialRequest, $this> */
    public function specialRequest(): BelongsTo
    {
        return $this->belongsTo(SpecialRequest::class, 'special_request_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id', 'id');
    }

    protected static function newFactory(): SpecialRequestStatusHistoryFactory
    {
        return SpecialRequestStatusHistoryFactory::new();
    }
}
