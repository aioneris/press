<?php

namespace App\Filament\Pages;

use Filament\Pages\Dashboard as BaseDashboard;

/**
 * The admin's first page: how the website is doing and what needs attention.
 * Called Overview, above Write, Publish, Grow and Earn.
 */
class Dashboard extends BaseDashboard
{
    protected static ?string $navigationLabel = 'Overview';

    protected static ?string $title = 'Overview';
}
