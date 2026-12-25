<?php

namespace App\Policies;

use App\Models\User;

/**
 * Newsletters: the send_newsletters permission (Administrators). Sending
 * reaches every subscriber, so it is its own permission, apart from forms.
 */
class NewsletterIssuePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionSafely('send_newsletters');
    }

    public function view(User $user): bool
    {
        return $user->hasPermissionSafely('send_newsletters');
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionSafely('send_newsletters');
    }

    public function update(User $user): bool
    {
        return $user->hasPermissionSafely('send_newsletters');
    }

    public function send(User $user): bool
    {
        return $user->hasPermissionSafely('send_newsletters');
    }

    public function delete(User $user): bool
    {
        return $user->hasPermissionSafely('send_newsletters');
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasPermissionSafely('send_newsletters');
    }
}
