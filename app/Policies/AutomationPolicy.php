<?php

namespace App\Policies;

use App\Models\Automation;
use App\Models\User;

/**
 * Who may decide what the website's app does by itself. Automations that
 * change records also need the permission to change records
 * (App\Services\Automations\Automations).
 */
class AutomationPolicy
{
    public const ABILITY = 'manage_automations';

    public function viewAny(User $user): bool
    {
        return $user->hasPermissionSafely(self::ABILITY);
    }

    public function view(User $user, Automation $automation): bool
    {
        return $user->hasPermissionSafely(self::ABILITY);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionSafely(self::ABILITY);
    }

    public function update(User $user, Automation $automation): bool
    {
        return $user->hasPermissionSafely(self::ABILITY);
    }

    public function delete(User $user, Automation $automation): bool
    {
        return $user->hasPermissionSafely(self::ABILITY);
    }
}
