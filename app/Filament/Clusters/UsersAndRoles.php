<?php

namespace App\Filament\Clusters;

use App\Filament\Resources\UserResource;
use Filament\Clusters\Cluster;
use Filament\Pages\Enums\SubNavigationPosition;

/**
 * Settings › Users and roles: accounts and what each role may do, behind one
 * menu item with a narrow side menu.
 */
class UsersAndRoles extends Cluster
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationLabel = 'Users and roles';

    protected static ?string $clusterBreadcrumb = 'Users and roles';

    protected static ?int $navigationSort = 1;

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Start;

    // The address the list of users always had still opens it.
    protected static ?string $slug = 'users';

    public static function getNavigationGroup(): ?string
    {
        return __('message.system_group');
    }

    /** People on the waiting list. */
    public static function getNavigationBadge(): ?string
    {
        return UserResource::canAccess() ? UserResource::getNavigationBadge() : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return UserResource::getNavigationBadgeColor();
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return UserResource::getNavigationBadgeTooltip();
    }
}
