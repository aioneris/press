<?php

namespace App\Observers;

use App\Models\User;
use App\Services\Audit\AuditLogger;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;

/**
 * Writes what staff do to other people's accounts in the admin to the
 * activity log: which fields changed, never what they hold.
 */
class RecordAccountChanges
{
    private const IGNORED = ['updated_at', 'remember_token', 'deleted_at', 'last_login_at'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function created(User $user): void
    {
        $this->record('user.created', $user);
    }

    public function updated(User $user): void
    {
        $changed = array_values(array_diff(array_keys($user->getChanges()), self::IGNORED));

        if ($changed !== []) {
            $this->record('user.updated', $user, ['changed' => $changed]);
        }
    }

    public function trashed(User $user): void
    {
        $this->record('user.deleted', $user);
    }

    public function restored(User $user): void
    {
        $this->record('user.restored', $user);
    }

    public function forceDeleted(User $user): void
    {
        $this->record('user.deleted_for_good', $user);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function record(string $action, User $user, array $properties = []): void
    {
        $actor = Auth::user();

        if (! $actor instanceof User || $actor->is($user) || Filament::getCurrentPanel()?->getId() !== 'admin') {
            return;
        }

        $this->audit->record($action, $actor, $user, $properties);
    }
}
