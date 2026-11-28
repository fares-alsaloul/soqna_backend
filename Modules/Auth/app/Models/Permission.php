<?php

namespace Modules\Auth\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Modules\Auth\Database\Factories\PermissionFactory;

/** Table `permissions` (docs/database/data-dictionary.md). Owned by the Auth module. */
class Permission extends Model
{
    /** @use HasFactory<PermissionFactory> */
    use HasFactory;

    protected $table = 'permissions';

    public const UPDATED_AT = null;

    protected $fillable = ['code', 'description'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsToMany<Role, $this, RolePermission> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_permissions', 'permission_id', 'role_id')
            ->using(RolePermission::class)
            ->withTimestamps(createdAt: 'created_at', updatedAt: false);
    }

    protected static function newFactory(): PermissionFactory
    {
        return PermissionFactory::new();
    }
}
