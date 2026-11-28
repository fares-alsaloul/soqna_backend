<?php

namespace Modules\Auth\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Modules\Auth\Database\Factories\UserRoleFactory;

/** Table `user_roles` (docs/database/data-dictionary.md). Owned by the Auth module. */
class UserRole extends Pivot
{
    /** @use HasFactory<UserRoleFactory> */
    use HasFactory;

    protected $table = 'user_roles';

    public $incrementing = false;

    public const UPDATED_AT = null;

    /** This pivot table has created_at only; a Pivot otherwise inherits its parent model's updated_at column. */
    public function getUpdatedAtColumn(): ?string
    {
        return null;
    }

    /** Written only by the owning service, never by mass assignment. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id', 'id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by', 'id');
    }

    protected static function newFactory(): UserRoleFactory
    {
        return UserRoleFactory::new();
    }
}
