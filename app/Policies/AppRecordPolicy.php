<?php

namespace App\Policies;

use App\Models\AppRecord;
use App\Models\User;

/**
 * Staff permissions for records in the admin panel, the same for every
 * record collection. What members may do is decided by the access rules of
 * each collection (App\Services\Apps\AccessRules), never here.
 */
class AppRecordPolicy
{
    public const EXPORT = 'export_records';

    public function viewAny(User $user): bool
    {
        return $user->hasPermissionSafely('view_any_record');
    }

    public function view(User $user, AppRecord $record): bool
    {
        return $user->hasPermissionSafely('view_any_record');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionSafely('create_record');
    }

    public function update(User $user, AppRecord $record): bool
    {
        return $user->hasPermissionSafely('update_record');
    }

    public function delete(User $user, AppRecord $record): bool
    {
        return $user->hasPermissionSafely('delete_record');
    }
}
