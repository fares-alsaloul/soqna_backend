<?php

namespace Modules\Auth\Services;

use App\Models\User;
use App\Support\Api\ApiException;
use App\Support\Api\ErrorCode;
use Illuminate\Support\Facades\DB;
use Modules\Audit\Contracts\AuditLogger;
use Modules\Auth\Models\Permission;
use Modules\Auth\Models\Role;

/**
 * Roles and staff accounts (D-58). Only the System Admin reaches these operations (roles.manage).
 *
 * Guards: system roles keep their permissions; customer and reseller roles never get admin permissions
 * or get assigned through staff management; the last active System Admin cannot lose that role.
 */
class StaffAccessService
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    /** @param  list<string>  $permissionCodes */
    public function createRole(string $code, string $name, ?string $description, array $permissionCodes): Role
    {
        $role = DB::transaction(function () use ($code, $name, $description, $permissionCodes): Role {
            $role = Role::query()->create(['code' => $code, 'name' => $name, 'description' => $description, 'is_system' => false]);
            $role->permissions()->sync($this->permissionIds($permissionCodes));

            return $role;
        });

        $this->permissions->flush();
        $this->audit->record('roles.created', $role, after: ['code' => $code, 'permissions' => $permissionCodes]);

        return $role->load('permissions');
    }

    /** @param  list<string>|null  $permissionCodes  null keeps the current permissions */
    public function updateRole(Role $role, ?string $name, ?string $description, ?array $permissionCodes): Role
    {
        if ($permissionCodes !== null && $role->is_system) {
            // system_admin always holds every permission; customer and reseller hold none.
            throw ApiException::fromCode(ErrorCode::ConflictState);
        }

        $before = ['name' => $role->name, 'permissions' => $role->permissions()->pluck('code')->sort()->values()->all()];

        DB::transaction(function () use ($role, $name, $description, $permissionCodes): void {
            $role->fill(array_filter(['name' => $name, 'description' => $description], fn ($v) => $v !== null))->save();

            if ($permissionCodes !== null) {
                $role->permissions()->sync($this->permissionIds($permissionCodes));
            }
        });

        $this->permissions->flush();
        $this->audit->record('roles.updated', $role, before: $before, after: [
            'name' => $role->name,
            'permissions' => $role->permissions()->pluck('code')->sort()->values()->all(),
        ]);

        return $role->load('permissions');
    }

    /** @param  list<string>  $roleCodes */
    public function createStaff(string $name, string $phone, ?string $email, string $password, array $roleCodes): User
    {
        $user = DB::transaction(function () use ($name, $phone, $email, $password, $roleCodes): User {
            $user = new User;
            $user->forceFill(['name' => $name, 'phone' => $phone, 'email' => $email, 'password' => $password])->save();
            $user->roles()->attach($this->staffRoleIds($roleCodes), ['assigned_by' => auth()->id()]);

            return $user;
        });

        $this->permissions->flush();
        $this->audit->record('staff.created', $user, after: ['roles' => $roleCodes]);

        // Load database defaults (status, locale, currency) into the model.
        return $user->refresh()->load('roles');
    }

    /**
     * Replaces the user's admin roles. Customer and reseller roles the user may hold are kept.
     *
     * @param  list<string>  $roleCodes
     */
    public function setStaffRoles(User $user, array $roleCodes): User
    {
        $newIds = $this->staffRoleIds($roleCodes);
        $before = $this->permissions->rolesFor($user);

        $systemAdminId = Role::query()->where('code', 'system_admin')->value('id');
        if (in_array('system_admin', $before, true) && ! in_array($systemAdminId, $newIds, true) && $this->activeSystemAdminCount() <= 1) {
            throw ApiException::fromCode(ErrorCode::ConflictState);
        }

        DB::transaction(function () use ($user, $newIds): void {
            $keep = $user->roles()->whereIn('code', PermissionService::NON_STAFF_ROLES)->pluck('roles.id')->all();
            $user->roles()->sync(collect([...$keep, ...$newIds])
                ->unique()
                ->mapWithKeys(fn (int $id) => [$id => ['assigned_by' => auth()->id()]])
                ->all());
        });

        $this->permissions->flush();
        $after = $this->permissions->rolesFor($user);
        $this->audit->record('staff.roles.updated', $user, before: ['roles' => $before], after: ['roles' => $after]);

        return $user->load('roles');
    }

    /**
     * @param  list<string>  $codes
     * @return list<int>
     */
    private function permissionIds(array $codes): array
    {
        $ids = Permission::query()->whereIn('code', $codes)->pluck('id', 'code');

        if ($ids->count() !== count(array_unique($codes))) {
            throw ApiException::fromCode(ErrorCode::ValidationFailed);
        }

        return $ids->values()->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  list<string>  $codes
     * @return list<int>
     */
    private function staffRoleIds(array $codes): array
    {
        $roles = Role::query()->whereIn('code', $codes)->whereNotIn('code', PermissionService::NON_STAFF_ROLES)->pluck('id', 'code');

        if ($roles->count() !== count(array_unique($codes))) {
            throw ApiException::fromCode(ErrorCode::ValidationFailed);
        }

        return $roles->values()->map(fn ($id) => (int) $id)->all();
    }

    private function activeSystemAdminCount(): int
    {
        return User::query()
            ->where('status', 'active')
            ->whereHas('roles', fn ($q) => $q->where('code', 'system_admin'))
            ->count();
    }
}
