<?php

namespace App\Filament;

use Filament\Navigation\NavigationGroup;
use Filament\Support\Icons\Heroicon;

/**
 * The admin's side menu, grouped by what a publisher does: Write, Publish,
 * Grow and Earn (publishing first), then Apps when they are
 * switched on, then Settings.
 */
final class AdminGroups
{
    /** Posts, categories, tags, collections and the media library. */
    public const WRITE = 'Write';

    /** Pages, design, reusable sections, error pages and redirects. */
    public const PUBLISH = 'Publish';

    /** Subscribers, comments, forms and their answers. */
    public const GROW = 'Grow';

    /** Membership plans, customers, payments and refunds. */
    public const EARN = 'Earn';

    /** Records, app roles and automations: shown only when apps are switched on. */
    public const APPS = 'Apps';

    public static function settings(): string
    {
        return __('message.system_group');
    }

    /**
     * In menu order. A group shows only when one of its items does.
     *
     * @return list<NavigationGroup>
     */
    public static function all(): array
    {
        return [
            NavigationGroup::make(self::WRITE)->icon(Heroicon::OutlinedPencil),
            NavigationGroup::make(self::PUBLISH)->icon(Heroicon::OutlinedMegaphone),
            NavigationGroup::make(self::GROW)->icon(Heroicon::OutlinedArrowTrendingUp),
            NavigationGroup::make(self::EARN)->icon(Heroicon::OutlinedBanknotes),
            NavigationGroup::make(self::APPS)->icon(Heroicon::OutlinedCube),
            NavigationGroup::make(self::settings())->icon(Heroicon::OutlinedCog8Tooth),
        ];
    }
}
