<?php

namespace App\Http;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\ErrorPage;
use App\Services\Website\Seo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Branded error pages for the website and member area. The admin panel,
 * Livewire and JSON clients keep Laravel's default responses, and server
 * errors keep the detailed debug page while APP_DEBUG is on. The words come
 * from Publish › Error pages. Exception details are never passed to the page.
 */
final class ErrorPages
{
    private const SERVER_ERRORS = [500, 503];

    public static function render(Response $response, Throwable $e, Request $request): Response
    {
        $status = $response->getStatusCode();

        if ($status === 419 && ! $request->expectsJson()) {
            return back()->with('status', __('The page expired. Please try again.'));
        }

        if (! self::applies($status, $request)) {
            return $response;
        }

        try {
            // An address no route matches never ran the Inertia middleware,
            // so its shared props (site, design, auth) are added here.
            if ($request->route() === null) {
                Inertia::share(app(HandleInertiaRequests::class)->share($request));
            }

            $content = ErrorPage::contentFor($status);
            $seo = app(Seo::class)->restricted($content['heading']);
            $page = Inertia::render('error', ['status' => $status, 'content' => $content, 'document_title' => $seo->title()])
                ->withViewData(['seo' => $seo->toArray()])
                ->toResponse($request);
        } catch (Throwable) {
            // Never let the error page hide the original error.
            return $response;
        }

        $page->setStatusCode($status);

        foreach (['Retry-After', 'Allow'] as $header) {
            if ($response->headers->has($header)) {
                $page->headers->set($header, $response->headers->get($header));
            }
        }

        return $page;
    }

    private static function applies(int $status, Request $request): bool
    {
        if (! in_array($status, ErrorPage::STATUSES, true)) {
            return false;
        }

        if (in_array($status, self::SERVER_ERRORS, true) && config('app.debug')) {
            return false;
        }

        if ($request->is('admin', 'admin/*', 'livewire/*', 'livewire-*/*', 'filament/*', 'webhooks/*', 'api/*')) {
            return false;
        }

        return $request->header('X-Inertia') !== null || ! $request->expectsJson();
    }
}
