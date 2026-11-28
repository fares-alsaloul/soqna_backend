<?php

namespace Modules\Auth\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Auth\Services\PermissionService;

/** PUT /admin/staff/{userId}/roles: the full list of admin roles (empty list removes admin access). */
class StaffRolesRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'roles' => ['present', 'array'],
            'roles.*' => ['string', 'distinct', Rule::exists('roles', 'code')->whereNotIn('code', PermissionService::NON_STAFF_ROLES)],
        ];
    }
}
