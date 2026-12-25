<?php

namespace App\Filament\Clusters;

use App\Filament\AdminGroups;
use Filament\Clusters\Cluster;
use Filament\Pages\Enums\SubNavigationPosition;

/**
 * Earn › Subscriptions: the plans sold, the pricing page that shows them
 * and customers' subscriptions, behind one menu item with a narrow side menu.
 */
class Subscriptions extends Cluster
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static ?string $navigationLabel = 'Subscriptions';

    protected static ?string $clusterBreadcrumb = 'Subscriptions';

    protected static ?int $navigationSort = 1;

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Start;

    protected static ?string $slug = 'subscriptions';

    public static function getNavigationGroup(): ?string
    {
        return AdminGroups::EARN;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('billing.enabled') && parent::shouldRegisterNavigation();
    }
}
