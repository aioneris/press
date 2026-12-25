<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\ImpersonationSession;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * In production, sends users whose account still uses a starter password to
 * a page where they can choose a new one, and keeps them there until they
 * do. Staff change it on their admin profile page; members in their account
 * settings. Local and staging installs are not blocked, so a fresh download
 * can be explored immediately with the seeded credentials.
 */
class RequirePasswordChange
{
    /**
     * Routes a flagged user may still reach. Livewire updates are allowed so
     * the admin profile form can be submitted; they only act on components
     * rendered by a page the user was allowed to open.
     */
    private const ALLOWED_ROUTES = [
        'settings.password.edit',
        'settings.password.update',
        'filament.admin.auth.profile',
        // First-run setup asks for a new password itself.
        'filament.admin.pages.setup',
        'filament.admin.auth.logout',
        'logout',
        // The website's own account page.
        'website.account',
        'user-password.update',
        '*livewire.update',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (
            ! $user instanceof User
            || ! $user->must_change_password
            || ! app()->isProduction()
            // Only the account owner can change the password. Keep the exit route reachable.
            || ImpersonationSession::isImpersonating()
            || $request->routeIs(...self::ALLOWED_ROUTES)
        ) {
            return $next($request);
        }

        $message = __('message.must_change_password');

        if (! $user->isStandardUser()) {
            Notification::make()->warning()->title($message)->persistent()->send();

            return redirect()->route('filament.admin.auth.profile');
        }

        return redirect()->route('settings.password.edit')->with('status', $message);
    }
}
