<?php

namespace App\Policies;

use App\Models\Entry;
use App\Models\User;

/**
 * Permissions for collection entries, the same for every collection. Super
 * administrators pass every check (Gate::before).
 */
class EntryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionSafely('view_any_entry');
    }

    public function view(User $user, Entry $entry): bool
    {
        return $user->hasPermissionSafely('view_any_entry');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionSafely('create_entry');
    }

    public function update(User $user, Entry $entry): bool
    {
        return $user->hasPermissionSafely('update_entry');
    }

    /**
     * Approve or return drafts that are in review.
     */
    public function review(User $user, Entry $entry): bool
    {
        return $user->hasPermissionSafely('review_entry');
    }

    /**
     * Publish, schedule, unpublish, archive and unarchive.
     */
    public function publish(User $user, Entry $entry): bool
    {
        return $user->hasPermissionSafely('publish_entry');
    }

    public function delete(User $user, Entry $entry): bool
    {
        return $user->hasPermissionSafely('delete_entry');
    }

    public function restore(User $user, Entry $entry): bool
    {
        return $user->hasPermissionSafely('restore_entry');
    }

    /**
     * Content is only ever soft-deleted through the application.
     */
    public function forceDelete(User $user, Entry $entry): bool
    {
        return false;
    }
}
