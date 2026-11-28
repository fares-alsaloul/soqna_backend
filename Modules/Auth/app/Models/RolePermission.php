<?php

namespace Modules\Auth\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Modules\Auth\Database\Factories\RolePermissionFactory;

/** Table `role_permissions` (docs/database/data-dictionary.md). Owned by the Auth module. */
class RolePermission extends Pivot
{
    /** @use HasFactory<RolePermissionFactory> */
    use HasFactory;

    protected $table = 'role_permissions';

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

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id', 'id');
    }

    /** @return BelongsTo<Permission, $this> */
    public function permission(): BelongsTo
    {
        return $this->belongsTo(Permission::class, 'permission_id', 'id');
    }

    protected static function newFactory(): RolePermissionFactory
    {
        return RolePermissionFactory::new();
    }
}
