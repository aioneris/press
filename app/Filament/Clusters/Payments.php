<?php

namespace App\Filament\Clusters;

use App\Filament\AdminGroups;
use App\Models\BillingPayment;
use Filament\Clusters\Cluster;
use Filament\Pages\Enums\SubNavigationPosition;

/**
 * Earn › Payments: bank transfer and crypto payments to confirm, and the
 * payment methods members can use, behind one menu item with a narrow side menu.
 */
class Payments extends Cluster
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationLabel = 'Payments';

    protected static ?string $clusterBreadcrumb = 'Payments';

    protected static ?int $navigationSort = 2;

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Start;

    protected static ?string $slug = 'payments';

    public static function getNavigationGroup(): ?string
    {
        return AdminGroups::EARN;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('billing.enabled') && parent::shouldRegisterNavigation();
    }

    /** Payments to review, as on the Payments list. */
    public static function getNavigationBadge(): ?string
    {
        $count = BillingPayment::query()->where('status', BillingPayment::SUBMITTED)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Payments to review';
    }
}
