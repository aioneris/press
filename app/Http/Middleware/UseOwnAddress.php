<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel builds links from the Host header, which the visitor chooses. A
 * request for a host that is not this site's own gets links to APP_URL, so a
 * made-up host never ends up in a password reset email or the cached sitemap.
 *
 * Not applied while APP_URL is still the localhost default: it would send
 * every link of a site that never set it to the wrong place.
 */
class UseOwnAddress
{
    public function handle(Request $request, Closure $next): Response
    {
        $own = Str::lower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        if (in_array($own, ['', 'localhost', '127.0.0.1'], true)) {
            return $next($request);
        }

        $hosts = array_map(Str::lower(...), [$own, ...(array) config('app.hosts')]);

        $known = in_array(Str::lower($request->getHost()), $hosts, true);

        URL::useOrigin($known ? null : (string) config('app.url'));
        URL::forceScheme($known ? null : parse_url((string) config('app.url'), PHP_URL_SCHEME));

        return $next($request);
    }
}
