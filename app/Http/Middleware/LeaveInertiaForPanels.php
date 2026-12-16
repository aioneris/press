<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The site's own pages (sign-in, registration, member area) are Inertia
 * pages; the admin panel is not. When an Inertia request is redirected into
 * a panel (signing in sends staff to the admin), the browser makes a full
 * visit instead of Inertia opening the panel in a dialog.
 */
class LeaveInertiaForPanels
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->header('X-Inertia') || ! $response instanceof RedirectResponse) {
            return $response;
        }

        $target = $response->getTargetUrl();

        return $this->isPanelUrl($target) ? Inertia::location($target) : $response;
    }

    private function isPanelUrl(string $url): bool
    {
        $path = '/'.ltrim((string) parse_url($url, PHP_URL_PATH), '/');

        foreach (Filament::getPanels() as $panel) {
            $panelPath = '/'.trim($panel->getPath(), '/');

            if ($path === $panelPath || str_starts_with($path, $panelPath.'/')) {
                return true;
            }
        }

        return false;
    }
}
