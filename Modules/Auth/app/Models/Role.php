<?php

namespace Modules\Auth\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Modules\Auth\Database\Factories\RoleFactory;

/** Table `roles` (docs/database/data-dictionary.md). Owned by the Auth module. */
class Role extends Model
{
    /** @use HasFactory<RoleFactory> */
    use HasFactory;

    protected $table = 'roles';

    protected $fillable = ['code', 'name', 'description', 'is_system'];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsToMany<Permission, $this, RolePermission> */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions', 'role_id', 'permission_id')
            ->using(RolePermission::class)
            ->withTimestamps(createdAt: 'created_at', updatedAt: false);
    }

    /** @return BelongsToMany<User, $this, UserRole> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_roles', 'role_id', 'user_id')
            ->using(UserRole::class)
            ->withPivot('assigned_by')
            ->withTimestamps(createdAt: 'created_at', updatedAt: false);
    }

    protected static function newFactory(): RoleFactory
    {
        return RoleFactory::new();
    }
}
