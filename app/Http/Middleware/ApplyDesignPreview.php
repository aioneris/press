<?php

namespace App\Http\Middleware;

use App\Services\Design\DesignPreview;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shows an unpublished website design to a visitor who is previewing one
 * (see DesignPreview). Those responses are never cached or indexed.
 */
class ApplyDesignPreview
{
    public function __construct(private readonly DesignPreview $preview) {}

    public function handle(Request $request, Closure $next): Response
    {
        $preview = $this->preview->current($request);

        if ($preview === null) {
            return $next($request);
        }

        $request->attributes->set('design.preview', $preview['design']);
        $request->attributes->set('design.preview_banner', ['label' => $preview['label'], 'mode' => $preview['mode'], 'live' => $preview['live'] ?? false]);

        $response = $next($request);

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
