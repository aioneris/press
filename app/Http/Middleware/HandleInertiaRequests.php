<?php

namespace App\Http\Middleware;

use App\Models\AppNotification;
use App\Models\Setting;
use App\Services\Analytics\AnalyticsIntegrations;
use App\Services\Design\Navigation;
use App\Services\Design\SiteDesignService;
use App\Services\Website\SiteInfo;
use App\Support\Features;
use App\Support\ImpersonationSession;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Tighten\Ziggy\Ziggy;

/**
 * Shares root template data and common props with Inertia.
 */
class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * Everything is read per request, never once at boot, so the values
     * are right in long-running servers and straight after a change.
     * Error pages for addresses no route matches use these too.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'site' => fn () => [
                'name' => Setting::getValue('site.name', 'Press by C'),
                'url' => Setting::getValue('site.url', 'https://pressbyc.com'),
                'description' => Setting::getValue('site.description', ''),
                'logo' => app(SiteInfo::class)->logo(),
                // Optional: shown instead of the logo while dark mode is on.
                'logo_dark' => app(SiteInfo::class)->darkLogo(),
                'favicon' => Setting::getValue('site.favicon', '/favicon.ico'),
                'timezone' => Setting::getValue('site.timezone', 'UTC'),
                'language' => app()->getLocale(),
            ],
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            // The public website's header, footer and menus.
            'design' => fn () => $this->design($request),
            // Outside analytics for the public layout: checked identifiers only, never script code.
            'analytics' => fn () => app(AnalyticsIntegrations::class)->forWebsite(),
            // Visitors previewing an unpublished design see a banner to leave it.
            'designPreview' => fn () => $request->attributes->has('design.preview_banner')
                ? [...$request->attributes->get('design.preview_banner'), 'exit_url' => route('design.preview.exit')]
                : null,
            'twoFactorEnabled' => fn () => Setting::getBooleanValue('features.enable_two_factor_auth', false),
            'maintenanceModeEnabled' => fn () => Setting::getBooleanValue('features.maintenance_mode', false),
            // Shown as a bar at the top of every page while maintenance mode is on.
            'maintenanceMessage' => fn () => Features::maintenanceMessage(),
            'isImpersonating' => fn () => ImpersonationSession::isImpersonating(),
            'impersonator' => fn () => ImpersonationSession::impersonator()?->only(['id', 'name', 'email']),
            'auth' => [
                'user' => $request->user(),
                'can_access_admin' => (bool) $request->user()?->canAccessPanel(Filament::getPanel('admin')),
            ],
            'features' => fn () => Features::forFrontend(),
            'modules' => [
                'billing' => [
                    'enabled' => Features::billing(),
                    'navigation' => [
                        'enabled' => (bool) config('billing.navigation.enabled'),
                        'show_pricing' => (bool) config('billing.navigation.show_pricing'),
                        'show_subscriptions' => (bool) config('billing.navigation.show_subscriptions'),
                    ],
                ],
            ],
            'status' => fn () => session('status'),
            'error' => fn () => session('error'),
            // Which website form was just sent, and its thank-you message.
            'formSubmitted' => fn () => session('form_submitted'),
            // What just happened in the website's app, and the block to say it in (null: the top of the page).
            'appNotice' => fn () => session('app_notice'),
            // Messages of the website's app the member has not read, for the header.
            'unreadMessages' => fn () => $request->user() !== null && self::isWebsitePage($request) && Features::apps() ? AppNotification::unread($request->user()) : 0,
            // Route list for ziggy's route() during server-side rendering, which only
            // renders full page loads. The browser has it from @routes already, so a
            // visit within the site (an Inertia request) is sent without it.
            ...($request->header('X-Inertia') ? [] : ['ziggy' => fn () => [
                ...(new Ziggy)->toArray(),
                'location' => $request->url(),
            ]]),
        ];
    }

    /** Website pages, and error pages, which have no route. */
    private static function isWebsitePage(Request $request): bool
    {
        return $request->routeIs('home', 'website.*', 'blog.*') || $request->attributes->has('design.preview') || $request->route() === null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function design(Request $request): ?array
    {
        if (! self::isWebsitePage($request)) {
            return null;
        }

        try {
            return app(Navigation::class)->resolve(app(SiteDesignService::class)->forRequest());
        } catch (QueryException) {
            return null;
        }
    }
}
