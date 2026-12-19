<?php

namespace App\Policies;

use App\Models\AppRole;
use App\Models\User;
use App\Services\Apps\AppRoles;

/**
 * Who may define the roles members hold in the website's app.
 */
class AppRolePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionSafely(AppRoles::ABILITY);
    }

    public function view(User $user, AppRole $role): bool
    {
        return $user->hasPermissionSafely(AppRoles::ABILITY);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionSafely(AppRoles::ABILITY);
    }

    public function update(User $user, AppRole $role): bool
    {
        return $user->hasPermissionSafely(AppRoles::ABILITY);
    }

    public function delete(User $user, AppRole $role): bool
    {
        return $user->hasPermissionSafely(AppRoles::ABILITY);
    }
}
