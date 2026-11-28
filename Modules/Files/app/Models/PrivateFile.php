<?php

namespace Modules\Files\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Files\Database\Factories\PrivateFileFactory;
use Modules\Files\Enums\PrivateFilePurpose;

/** Table `private_files` (docs/database/data-dictionary.md). Owned by the Files module. */
class PrivateFile extends Model
{
    /** @use HasFactory<PrivateFileFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'private_files';

    public const UPDATED_AT = null;

    protected $fillable = ['purpose', 'disk', 'path', 'original_name', 'mime_type', 'size_bytes', 'sha256', 'delete_after', 'purged_at'];

    protected function casts(): array
    {
        return [
            'purpose' => PrivateFilePurpose::class,
            'delete_after' => 'datetime',
            'purged_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by', 'id');
    }

    protected static function newFactory(): PrivateFileFactory
    {
        return PrivateFileFactory::new();
    }
}
