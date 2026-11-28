<?php

namespace Modules\Assistant\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Assistant\Database\Factories\AiAssistantUsageFactory;
use Modules\Assistant\Enums\AiAssistantUsageQueryType;
use Modules\Currency\Models\Currency;
use Modules\Files\Models\PrivateFile;
use Modules\SpecialRequests\Models\SpecialRequest;

/** Table `ai_assistant_usage` (docs/database/data-dictionary.md). Owned by the Assistant module. */
class AiAssistantUsage extends Model
{
    /** @use HasFactory<AiAssistantUsageFactory> */
    use HasFactory;

    protected $table = 'ai_assistant_usage';

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'query_type', 'query_text', 'image_file_id', 'provider', 'result_product_ids', 'cost_amount', 'cost_currency', 'suggested_special_request_id'];

    protected function casts(): array
    {
        return [
            'query_type' => AiAssistantUsageQueryType::class,
            'result_product_ids' => 'array',
            'cost_amount' => 'decimal:6',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /** @return BelongsTo<PrivateFile, $this> */
    public function imageFile(): BelongsTo
    {
        return $this->belongsTo(PrivateFile::class, 'image_file_id', 'id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function costCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'cost_currency', 'code');
    }

    /** @return BelongsTo<SpecialRequest, $this> */
    public function suggestedSpecialRequest(): BelongsTo
    {
        return $this->belongsTo(SpecialRequest::class, 'suggested_special_request_id', 'id');
    }

    protected static function newFactory(): AiAssistantUsageFactory
    {
        return AiAssistantUsageFactory::new();
    }
}
