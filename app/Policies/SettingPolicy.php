<?php

namespace App\Policies;

use App\Models\User;

/**
 * Class SettingPolicy.
 */
class SettingPolicy
{
    public function modify(User $user): bool
    {
        return $user->hasPermissionSafely('modify_settings_role');
    }

    /**
     * Email, social sign-in, payment, storage and error logging credentials:
     * super admins only.
     */
    public function manageCredentials(User $user): bool
    {
        return $user->isSuperAdmin();
    }
}
