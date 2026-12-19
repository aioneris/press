<?php

namespace App\Policies;

use App\Models\ContentCollection;
use App\Models\User;

/**
 * Who may define collections and their fields. Writing entries is separate:
 * see EntryPolicy.
 */
class ContentCollectionPolicy
{
    public const PERMISSION = 'manage_collections';

    public function viewAny(User $user): bool
    {
        return $user->hasPermissionSafely(self::PERMISSION);
    }

    public function view(User $user, ContentCollection $collection): bool
    {
        return $user->hasPermissionSafely(self::PERMISSION);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionSafely(self::PERMISSION);
    }

    public function update(User $user, ContentCollection $collection): bool
    {
        return $user->hasPermissionSafely(self::PERMISSION);
    }

    public function delete(User $user, ContentCollection $collection): bool
    {
        return $user->hasPermissionSafely(self::PERMISSION);
    }
}
