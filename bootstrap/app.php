<?php

use App\Http\ErrorPages;
use App\Http\Middleware\ApplyDesignPreview;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\EnsureMemberArea;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LeaveInertiaForPanels;
use App\Http\Middleware\MaintenanceModeEnabled;
use App\Http\Middleware\RedirectMissingPages;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\TrackPageView;
use App\Http\Middleware\UseOwnAddress;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(UseOwnAddress::class);

        // Changing or resetting a password signs out every other browser, on every page.
        $middleware->authenticateSessions();

        $middleware->web(append: [
            ApplyDesignPreview::class,
            HandleInertiaRequests::class,
            LeaveInertiaForPanels::class,
            // Maintenance mode covers the whole site (see its list of open addresses).
            MaintenanceModeEnabled::class,
            AddLinkHeadersForPreloadedAssets::class,
            RequirePasswordChange::class,
            TrackPageView::class,
            RedirectMissingPages::class,
        ]);

        $middleware->alias([
            'feature' => EnsureFeatureEnabled::class,
            'members' => EnsureMemberArea::class,
        ]);

        $middleware->preventRequestForgery(except: [
            'webhooks/stripe', 'webhooks/paystack', 'webhooks/mail/*',
            // Signed, and posted by mail apps for one-click unsubscribe (RFC 8058).
            'newsletter/unsubscribe/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->respond(fn (Response $response, Throwable $e, Request $request) => ErrorPages::render($response, $e, $request));
    })->create();
