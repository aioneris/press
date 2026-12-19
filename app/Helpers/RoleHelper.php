<?php

namespace App\Helpers;

use App\Models\Role;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Provides role naming and visibility helper utilities.
 */
class RoleHelper
{
    public static function superAdminRoleName(): string
    {
        return User::superAdminRoleName();
    }

    public static function canManageRolePermissions(?User $user = null): bool
    {
        $user ??= auth()->user();

        return (bool) (
            $user?->isSuperAdmin()
            || $user?->hasPermissionSafely('assign_core_role')
        );
    }

    public static function assertCanSubmitRolePermissions(Collection $submitted, ?Collection $original = null): void
    {
        if (static::canManageRolePermissions()) {
            return;
        }

        $original ??= collect();

        if ($submitted->sort()->values()->all() !== $original->sort()->values()->all()) {
            abort(403, 'You are not authorized to modify role-related permissions.');
        }
    }

    /**
     * Nobody can hand out a permission they do not have themselves, or a role
     * would be a way to get it.
     *
     * @param  Collection<int, string>  $permissions
     */
    public static function canGive(Collection $permissions, ?User $user = null): bool
    {
        $user ??= auth()->user();

        return static::canManageRolePermissions($user)
            || ($user !== null && $permissions->every(fn (string $name): bool => $user->hasPermissionSafely($name)));
    }

    public static function assertCanGive(Collection $permissions): void
    {
        abort_unless(static::canGive($permissions), 403, 'You can only give permissions you have yourself.');
    }

    /**
     * Role names are compared without regard to case, accents or spaces.
     */
    public static function normalizeName(?string $name): string
    {
        return Str::lower(trim((string) preg_replace('/[\s\p{Cf}]+/u', ' ', (string) $name)));
    }

    public static function isReservedName(?string $name): bool
    {
        $plain = preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii(static::normalizeName($name))));

        return in_array($plain, ['admin', 'user', Str::lower(static::superAdminRoleName())], true);
    }

    public static function roleHasRoleManagementPermissions(Role $role): bool
    {
        return $role->permissions
            ->pluck('name')
            ->contains(fn (string $name): bool => str($name)->endsWith('_role'));
    }

    public static function canManageAssignments(Role $role): bool
    {
        $user = auth()->user();

        if (! $user || ! $user->can('update', $role)) {
            return false;
        }

        if (in_array(strtolower($role->name), [strtolower(static::superAdminRoleName()), 'user'], true)) {
            return $user->hasPermissionSafely('assign_core_role');
        }

        if (static::roleHasRoleManagementPermissions($role)) {
            return static::canManageRolePermissions($user);
        }

        return static::canGive($role->permissions->pluck('name'), $user);
    }

    public static function canDetachRoleFromUser(Role $role, User $user): bool
    {
        if (! static::canManageAssignments($role)) {
            return false;
        }

        if (strtolower($role->name) !== strtolower(static::superAdminRoleName())) {
            return true;
        }

        return static::getAdminCount() > 1 || ! $user->isSuperAdmin();
    }

    public static function recordAssignment(string $action, Model $user, Model $role): void
    {
        app(AuditLogger::class)->record($action, auth()->user(), $user, ['role' => $role->getAttribute('name')]);
    }

    public static function getAdminCount(): int
    {
        return DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', static::superAdminRoleName())
            ->count();
    }
}
