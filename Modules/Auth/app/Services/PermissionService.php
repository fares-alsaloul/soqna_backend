<?php

namespace Modules\Auth\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Role-level permissions read from the database (D-58), cached per user.
 *
 * The cache key includes a global version; any change to roles, role permissions or user roles
 * calls flush(), which bumps the version so every user's permissions are re-read.
 */
class PermissionService
{
    /** Roles that are not admin roles: they never open the admin panel (BR-012, BR-018). */
    public const NON_STAFF_ROLES = ['customer', 'reseller'];

    private const VERSION_KEY = 'auth.permissions.version';

    /** @return list<string> */
    public function permissionsFor(User $user): array
    {
        return Cache::rememberForever($this->key($user, 'permissions'), fn (): array => DB::table('user_roles')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'user_roles.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('user_roles.user_id', $user->getKey())
            ->distinct()
            ->orderBy('permissions.code')
            ->pluck('permissions.code')
            ->all());
    }

    /** @return list<string> */
    public function rolesFor(User $user): array
    {
        return Cache::rememberForever($this->key($user, 'roles'), fn (): array => DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('user_roles.user_id', $user->getKey())
            ->orderBy('roles.code')
            ->pluck('roles.code')
            ->all());
    }

    public function has(User $user, string $permission): bool
    {
        return in_array($permission, $this->permissionsFor($user), true);
    }

    /** Holds at least one admin role. */
    public function isStaff(User $user): bool
    {
        return array_diff($this->rolesFor($user), self::NON_STAFF_ROLES) !== [];
    }

    /** Call after any change to roles, role permissions or user roles. */
    public function flush(): void
    {
        Cache::forever(self::VERSION_KEY, $this->version() + 1);
    }

    private function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 1);
    }

    private function key(User $user, string $kind): string
    {
        return "auth.v{$this->version()}.user.{$user->getKey()}.{$kind}";
    }
}
