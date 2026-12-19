<?php

namespace App\Providers\Filament;

use App\Extensions\AdminPanelExtensions;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\SiteSettings;
use App\Http\Middleware\AuthenticateAdmin;
use App\Http\Middleware\RedirectToSetup;
use App\Http\Middleware\RequirePasswordChange;
use App\Models\Setting;
use App\Services\Design\AdminPalette;
use App\Services\Design\SiteDesignService;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Throwable;

/**
 * Class AdminPanelProvider.
 */
class AdminPanelProvider extends PanelProvider
{
    private const DEFAULT_BRAND_NAME = 'Press by C';

    public function boot(): void
    {
        // Form dialogs show an icon chip beside their title.
        CreateAction::configureUsing(fn (CreateAction $action) => $action->modalIcon(Heroicon::OutlinedPlusCircle));
        EditAction::configureUsing(fn (EditAction $action) => $action->modalIcon(Heroicon::OutlinedPencilSquare));
    }

    public function name(): string
    {
        $name = $this->settingsTableExists() ? Setting::getValue('site.name') : null;

        return is_string($name) && trim($name) !== '' ? $name : self::DEFAULT_BRAND_NAME;
    }

    private function settingsTableExists(): bool
    {
        try {
            return Schema::hasTable('settings');
        } catch (Throwable) {
            return false;
        }
    }

    public function panel(Panel $panel): Panel
    {
        $panel = $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->profile(EditProfile::class, isSimple: false)
            // The logo opens the website's homepage, as it does everywhere else.
            ->homeUrl(fn () => url('/'))
            ->brandName(fn () => $this->name())
            ->brandLogo(fn () => view('filament.brand', ['name' => $this->name()]))
            ->brandLogoHeight('2rem')
            ->favicon(asset('favicon.svg'))
            // The admin follows the live website theme's primary colour and font.
            ->colors(fn () => [
                'primary' => AdminPalette::from(app(SiteDesignService::class)->brand()['primary']),
                'gray' => Color::Slate,
            ])
            ->font(fn () => app(SiteDesignService::class)->brand()['font'], provider: LocalFontProvider::class)
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->sidebarWidth('16rem')
            // Group icons show only while the sidebar is collapsed: each group
            // then opens as a flyout (see the sidebar group view override).
            ->navigationGroups([
                NavigationGroup::make('Website')->icon(Heroicon::OutlinedGlobeAlt),
                NavigationGroup::make('Collections')->icon(Heroicon::OutlinedRectangleStack),
                NavigationGroup::make('App')->icon(Heroicon::OutlinedInboxStack),
                NavigationGroup::make('Components')->icon(Heroicon::OutlinedSquares2x2),
                NavigationGroup::make('Administrative')->icon(Heroicon::OutlinedBriefcase),
                NavigationGroup::make(__('message.system_group'))->icon(Heroicon::OutlinedCog6Tooth),
            ])
            ->breadcrumbs(false)
            ->sidebarCollapsibleOnDesktop()
            // No search box in the top bar: the menu is short enough, and each list has its own search.
            ->globalSearch(false)
            ->renderHook(PanelsRenderHook::BODY_END, fn () => view('filament.sidebar-accordion'))
            // Custom CSS from Design > Custom CSS, after the theme so it wins. Add ?safe-css to any admin address to skip it.
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => request()->has('safe-css') ? '' : view('filament.custom-css', ['css' => app(SiteDesignService::class)->customCss('admin')]))
            ->renderHook(PanelsRenderHook::PAGE_HEADER_HEADING_BEFORE, fn (array $scopes = []) => view('filament.page-eyebrow', ['scopes' => $scopes]))
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            // Sections with their own side menu, such as Administrative › Subscriptions.
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\\Filament\\Clusters')
            ->pages([
                Pages\Dashboard::class,
                SiteSettings::class,

            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                // Filament's check, but members are sent to their own area.
                AuthenticateAdmin::class,
                // Setup first: it asks for a new password itself.
                RedirectToSetup::class,
                RequirePasswordChange::class,
            ])
            ->plugins([
                FilamentShieldPlugin::make(),
            ]);

        // Pages and plugins added by installed packages.
        return app(AdminPanelExtensions::class)->apply($panel);
    }
}
