<?php

namespace Modules\SpecialRequests\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Files\Models\PrivateFile;
use Modules\SpecialRequests\Database\Factories\SpecialRequestImageFactory;

/** Table `special_request_images` (docs/database/data-dictionary.md). Owned by the SpecialRequests module. */
class SpecialRequestImage extends Model
{
    /** @use HasFactory<SpecialRequestImageFactory> */
    use HasFactory;

    protected $table = 'special_request_images';

    public const UPDATED_AT = null;

    protected $fillable = ['special_request_id', 'file_id'];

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

    /** @return BelongsTo<PrivateFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(PrivateFile::class, 'file_id', 'id');
    }

    protected static function newFactory(): SpecialRequestImageFactory
    {
        return SpecialRequestImageFactory::new();
    }
}
