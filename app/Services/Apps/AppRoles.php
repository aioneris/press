<?php

namespace App\Services\Apps;

use App\Models\AppRole;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Roles members hold in the website's app. Given by staff, or taken by a
 * member themselves where the role allows it.
 */
class AppRoles
{
    public const ABILITY = 'manage_app_roles';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Roles a member can add to their own account now.
     *
     * @return Collection<int, AppRole>
     */
    public function joinable(?User $user): Collection
    {
        $member = AccessRules::member($user);

        return $member === null ? collect() : AppRole::query()->where('joinable', true)
            ->whereDoesntHave('users', fn ($query) => $query->whereKey($member->getKey()))
            ->orderBy('name')->get();
    }

    /**
     * @throws AuthorizationException
     */
    public function join(User $user, AppRole $role): void
    {
        if (! $role->joinable || AccessRules::member($user) === null) {
            throw new AuthorizationException;
        }

        // Only this one, so a role staff take away at the same moment does not come back.
        $this->change($user, $user, fn () => $user->appRoles()->syncWithoutDetaching([$role->getKey() => ['created_at' => now()]]));
    }

    /**
     * @throws AuthorizationException
     */
    public function leave(User $user, AppRole $role): void
    {
        if (! $role->joinable) {
            throw new AuthorizationException;
        }

        $this->change($user, $user, fn () => ['attached' => [], 'detached' => $user->appRoles()->detach($role->getKey()) > 0 ? [$role->getKey()] : []]);
    }

    /**
     * Staff choose all the roles of a member.
     *
     * @param  array<array-key, mixed>  $roleIds
     */
    public function assign(User $actor, User $member, array $roleIds): void
    {
        Gate::forUser($actor)->authorize(self::ABILITY);
        $ids = AppRole::query()->whereKey($roleIds)->pluck('id')->all();
        $this->change($actor, $member, fn () => $member->appRoles()->syncWithPivotValues($ids, ['created_at' => now()]));
    }

    /**
     * @param  callable(): array<string, array<array-key, int|string>>  $apply  Returns the IDs "attached" and "detached".
     */
    private function change(User $actor, User $member, callable $apply): void
    {
        DB::transaction(function () use ($actor, $member, $apply): void {
            $changes = $apply();

            if ($changes['attached'] !== [] || $changes['detached'] !== []) {
                $names = fn (array $ids): array => AppRole::query()->whereKey($ids)->pluck('key')->all();
                $this->audit->record('app_roles.changed', $actor, $member, ['added' => $names($changes['attached']), 'removed' => $names($changes['detached'])]);
            }
        });
    }
}
