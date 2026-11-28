<?php

namespace Modules\Reviews\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Reviews\Database\Factories\ReviewReportFactory;
use Modules\Reviews\Enums\ReviewReportStatus;

/** Table `review_reports` (docs/database/data-dictionary.md). Owned by the Reviews module. */
class ReviewReport extends Model
{
    /** @use HasFactory<ReviewReportFactory> */
    use HasFactory;

    protected $table = 'review_reports';

    public const UPDATED_AT = null;

    protected $fillable = ['review_id', 'reason', 'handled_at'];

    protected function casts(): array
    {
        return [
            'status' => ReviewReportStatus::class,
            'handled_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ProductReview, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(ProductReview::class, 'review_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by', 'id');
    }

    protected static function newFactory(): ReviewReportFactory
    {
        return ReviewReportFactory::new();
    }
}
