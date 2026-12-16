<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use App\Models\User;
use App\Support\Features;
use App\Support\ImpersonationSession;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Maintenance mode (Site Settings): while it is on, the whole site (public
 * website and member area) shows the maintenance page, except to staff
 * allowed to bypass it. Signing in, the admin panel and machine endpoints
 * stay open, so staff can get in and switch it off and payments keep working.
 */
class MaintenanceModeEnabled
{
    /**
     * Addresses that stay open during maintenance.
     */
    public const OPEN = [
        // The admin panel, Livewire (its address carries a hash, such as
        // livewire-1a2b3c4d/update) and Filament assets.
        'admin', 'admin/*', 'livewire*', 'filament/*',
        // Signing in, so staff can reach the site and the admin.
        'login', 'logout', 'two-factor-challenge', 'forgot-password', 'reset-password', 'reset-password/*',
        'user/confirm-password', 'user/confirmed-password-status',
        'login/*', 'auth/*/callback', 'magic/*', 'impersonate/leave',
        // Machines: health checks and payment webhooks.
        'up', 'webhooks/*',
    ];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! Setting::getBooleanValue('features.maintenance_mode', false) || $request->is(...self::OPEN)) {
            return $next($request);
        }

        $user = ImpersonationSession::impersonator() ?? auth()->user();

        if ($user && $user->can('byPassMaintenanceRole', User::class)) {
            return $next($request);
        }

        // Rendered through Inertia so the page gets the shared data (site
        // name, features...) its layout needs; without it the page was blank.
        $response = Inertia::render('auth/maintenance', [
            'message' => Features::maintenanceMessage(),
        ])->toResponse($request)->setStatusCode(503);
        $response->headers->set('Retry-After', '600');

        return $response;
    }
}
