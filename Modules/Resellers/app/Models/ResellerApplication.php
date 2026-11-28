<?php

namespace Modules\Resellers\Models;

use App\Models\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Files\Models\PrivateFile;
use Modules\Resellers\Database\Factories\ResellerApplicationFactory;
use Modules\Resellers\Enums\ResellerApplicationStatus;

/** Table `reseller_applications` (docs/database/data-dictionary.md). Owned by the Resellers module. */
class ResellerApplication extends Model
{
    /** @use HasFactory<ResellerApplicationFactory> */
    use HasFactory, HasPublicId;

    protected $table = 'reseller_applications';

    protected $fillable = ['user_id', 'full_name', 'phone', 'city', 'email', 'marketing_channels', 'additional_info', 'id_proof_file_id', 'review_note', 'reapply_allowed_at'];

    protected function casts(): array
    {
        return [
            'marketing_channels' => 'array',
            'status' => ResellerApplicationStatus::class,
            'reviewed_at' => 'datetime',
            'reapply_allowed_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /** @return BelongsTo<PrivateFile, $this> */
    public function idProofFile(): BelongsTo
    {
        return $this->belongsTo(PrivateFile::class, 'id_proof_file_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by', 'id');
    }

    protected static function newFactory(): ResellerApplicationFactory
    {
        return ResellerApplicationFactory::new();
    }
}
